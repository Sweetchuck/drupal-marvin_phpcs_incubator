<?php

declare(strict_types=1);

namespace Drush\Commands\marvin_phpcs_incubator;

use Drupal\marvin\CommandEvent as BaseCommandEvent;
use Drupal\marvin\Lint\CommandEvent as LintCommandEvent;
use Drupal\marvin\MarvinTaskDefinitionCommandTrait;
use Drupal\marvin\Utils;
use Drupal\marvin_git\GitHook\CommandEvent as GitHookCommandEvent;
use Drupal\marvin_incubator\CommandsBaseTrait;
use Drupal\marvin_incubator\ContainerInitializer;
use Drupal\marvin_incubator\Package\Handler as PackageHandler;
use Drupal\marvin_phpcs\PhpcsCommandTrait;
use Drush\Boot\DrupalBootLevels;
use Drush\Attributes\Bootstrap as CliBootstrap;
use Drush\Commands\AutowireTrait;
use Drush\Config\DrushConfig;
use League\Container\ContainerAwareInterface;
use League\Container\ContainerAwareTrait;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Robo\Collection\CallableTask;
use Robo\Collection\CollectionBuilder;
use Robo\Collection\Tasks as ForEachTaskLoader;
use Robo\Contract\BuilderAwareInterface;
use Robo\State\Data as RoboState;
use Robo\TaskAccessor;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[AsCommand(
  name: self::NAME,
  description: 'Runs "phpcs" in the directory of the given packages.',
)]
#[CliBootstrap(level: DrupalBootLevels::NONE)]
class MarvinLintPhpcsCommand extends Command implements BuilderAwareInterface, ContainerAwareInterface {

  use ContainerAwareTrait;
  use AutowireTrait {
    create as protected autowireCreate;
  }
  use TaskAccessor;
  use ForEachTaskLoader;
  use CommandsBaseTrait;
  use PhpcsCommandTrait;
  use MarvinTaskDefinitionCommandTrait;

  public const string NAME = 'marvin:lint:phpcs';

  protected ?array $packages = NULL;

  protected function getPackages(): array {
    if (!$this->packages) {
      $this->packages = $this->packageHandler->collect(
        '.',
        $this->utils->getComposerJsonFileName(),
      );
    }

    return $this->packages;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): self {
    ContainerInitializer::initialize($container);

    return self::autowireCreate($container);
  }

  public function __construct(
    #[Autowire('config')]
    protected DrushConfig $drushConfig,
    #[Autowire('eventDispatcher')]
    protected EventDispatcherInterface $eventDispatcher,
    #[Autowire(Utils::class)]
    protected Utils $utils,
    #[Autowire(PackageHandler::class)]
    protected PackageHandler $packageHandler,
    #[Autowire(LoggerInterface::class)]
    protected LoggerInterface $logger,
  ) {
    parent::__construct();
    $this->eventDispatcher->addListener(
      LintCommandEvent::EVENT_RUN_TASKS_COLLECT,
      $this->onEventMarvinLintTasksCollect(...),
    );

    if (class_exists(GitHookCommandEvent::class)) {
      $this->eventDispatcher->addListener(
        GitHookCommandEvent::EVENT_PRE_COMMIT_TASKS_COLLECT,
        $this->onEventMarvinGitHookPreCommitTasksCollect(...),
      );
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function getLinterInfo(): array {
    return [
      'id' => 'phpcs',
    ];
  }

  /**
   * {@inheritdoc}
   */
  #[\Override]
  protected function configure(): void {
    parent::configure();
    $this
      ->addArgument(
        'packageNames',
        InputArgument::IS_ARRAY,
        'Package names. Run "drush marvin:mde:list" to see the list of available packages.',
      )
      ->addUsage('First ::addUsage() goes into /dev/null')
      ->addUsage('my_module_01 drupal/my_module_02');
  }

  /**
   * {@inheritdoc}
   */
  #[\Override]
  public function execute(InputInterface $input, OutputInterface $output): int {
    try {
      $this->validate($input, $output);
    }
    catch (\Throwable $exception) {
      $this->logger->error($exception->getMessage());

      return self::FAILURE;
    }

    $event = new LintCommandEvent(
      $input,
      $output,
      NULL,
      $this->collectionBuilder(),
      [],
    );
    $event->taskDefinitions += $this->getTaskDefsInitStateDataBase($event);
    $event->taskDefinitions += $this->getTaskDefsRunPhpcs($event);

    return $this->mtdRun(
      self::NAME,
      $event->collectionBuilder,
      $event->taskDefinitions,
    );
  }

  protected function validate(InputInterface $input, OutputInterface $output): void {
    $packageNames = $this
      ->packageHandler
      ->normalizePackageNames($input->getArgument('packageNames'));

    $packages = $this->getPackages();
    $unknownPackageNames = array_diff(
      $packageNames,
      array_keys($packages),
    );

    if ($unknownPackageNames) {
      throw new \InvalidArgumentException(sprintf(
        'Unknown packages: %s',
        implode(', ', $unknownPackageNames),
      ));
    }
  }

  public function onEventMarvinLintTasksCollect(LintCommandEvent $event): void {
    $event->taskDefinitions += $this->getTaskDefsRunPhpcs($event);
  }

  public function onEventMarvinGitHookPreCommitTasksCollect(GitHookCommandEvent $event): void {
    $event->taskDefinitions += $this->getTaskDefsRunPhpcs($event);
  }

  protected function getTaskDefsRunPhpcs(BaseCommandEvent $event): array {
    $taskForEach = $this->taskForEach();
    $taskForEach
      ->iterationMessage('Runs "phpcs" in {key}')
      ->deferTaskConfiguration('setIterable', 'packages')
      ->withBuilder(function (
        CollectionBuilder $builder,
        string $packageName,
        array $package,
      ) use ($taskForEach): void {
        $state = $taskForEach->getState();

        $reportsDir = Path::join(
          $this->utils->getProjectRootDir($this->drushConfig),
          'managedDrupalExtension',
          $package['nameProject'],
          'reports',
        );

        $builder->addTask(
          $this->getTaskLintPhpcsExtension(
            $package['path'],
            'vendor/bin',
            $reportsDir,
            $state['gitHookName'] ?? NULL,
          ),
        );
      });

    return [
      'Execute-Phpcs.marvin_phpcs_incubator' => [
        'weight' => 20,
        'description' => 'Runs "phpcs".',
        'task' => $taskForEach,
      ],
    ];
  }

}
