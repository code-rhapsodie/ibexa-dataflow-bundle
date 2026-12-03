<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Tests\Mcp;

use CodeRhapsodie\DataflowBundle\DataflowType\AbstractDataflowType;
use CodeRhapsodie\DataflowBundle\DataflowType\DataflowBuilder;
use CodeRhapsodie\DataflowBundle\Entity\Job;
use CodeRhapsodie\DataflowBundle\Entity\ScheduledDataflow;
use CodeRhapsodie\DataflowBundle\ExceptionsHandler\NullExceptionHandler;
use CodeRhapsodie\DataflowBundle\Gateway\JobGateway as DataflowJobGateway;
use CodeRhapsodie\DataflowBundle\Registry\DataflowTypeRegistry;
use CodeRhapsodie\DataflowBundle\Repository\JobRepository;
use CodeRhapsodie\DataflowBundle\Repository\ScheduledDataflowRepository;
use CodeRhapsodie\DataflowBundle\SchemaProvider\DataflowSchemaProvider;
use CodeRhapsodie\IbexaDataflowBundle\Gateway\JobGateway;
use CodeRhapsodie\IbexaDataflowBundle\Gateway\ScheduledDataflowGateway;
use CodeRhapsodie\IbexaDataflowBundle\Log\JobLogReader;
use CodeRhapsodie\IbexaDataflowBundle\Log\LogSearcher;
use CodeRhapsodie\IbexaDataflowBundle\Mcp\DataflowCapabilities;
use CodeRhapsodie\IbexaDataflowBundle\Mcp\DataflowOptionsInspector;
use CodeRhapsodie\IbexaDataflowBundle\Mcp\RunConfirmation;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\DriverManager;
use Ibexa\Core\MVC\Symfony\Security\Authorization\Attribute;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Runs the MCP tools on top of the real gateways and repositories, with an in-memory SQLite database.
 */
class DataflowCapabilitiesTest extends TestCase
{
    private Connection $connection;
    private SqliteJobRepository $jobRepository;
    private SqliteScheduledDataflowRepository $scheduledRepository;

    /** @var list<string> */
    private array $granted = ['view', 'edit'];

    private DataflowCapabilities $tools;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        foreach ((new DataflowSchemaProvider())->createSchema()->toSql($this->connection->getDatabasePlatform()) as $sql) {
            $this->connection->executeStatement($sql);
        }

        $this->jobRepository = new SqliteJobRepository($this->connection);
        $this->scheduledRepository = new SqliteScheduledDataflowRepository($this->connection);

        $registry = new DataflowTypeRegistry();
        $registry->registerDataflowType(new ImportDataflowType());

        $storage = new TokenStorage();
        $storage->setToken(new UsernamePasswordToken(new InMemoryUser('alice', null), 'main'));

        $authorizationChecker = new class($this->granted) implements AuthorizationCheckerInterface {
            public function __construct(private array &$granted)
            {
            }

            public function isGranted(mixed $attribute, mixed $subject = null): bool
            {
                return $attribute instanceof Attribute && $attribute->module === 'ibexa_dataflow' && in_array($attribute->function, $this->granted, true);
            }
        };

        $this->tools = new DataflowCapabilities(
            new ScheduledDataflowGateway($this->scheduledRepository),
            new JobGateway($this->jobRepository, new DataflowJobGateway($this->jobRepository, new NullExceptionHandler())),
            $registry,
            new JobLogReader(),
            new LogSearcher(),
            new RunConfirmation('secret', $storage),
            new DataflowOptionsInspector($registry),
            $authorizationChecker,
        );
    }

    private function createJob(string $label, int $status = Job::STATUS_COMPLETED, ?int $scheduledId = null, ?array $exceptions = null, ?string $type = null): Job
    {
        $job = (new Job())
            ->setLabel($label)
            ->setStatus($status)
            ->setDataflowType($type ?? ImportDataflowType::class)
            ->setOptions(['file' => 'a.csv'])
            ->setRequestedDate(new \DateTime('2026-01-01 10:00:00', new \DateTimeZone('UTC')))
            ->setStartTime(new \DateTime('2026-01-01 10:00:00', new \DateTimeZone('UTC')))
            ->setEndTime(new \DateTime('2026-01-01 10:00:42', new \DateTimeZone('UTC')))
            ->setScheduledDataflowId($scheduledId)
            ->setCount(12)
            ->setExceptions($exceptions);
        $this->jobRepository->save($job);

        return $job;
    }

    private function createScheduled(string $label, bool $enabled = true): ScheduledDataflow
    {
        $scheduled = (new ScheduledDataflow())
            ->setLabel($label)
            ->setDataflowType(ImportDataflowType::class)
            ->setOptions(['file' => 'daily.csv'])
            ->setFrequency('1 day')
            ->setNext(new \DateTime('2026-02-01 03:00:00', new \DateTimeZone('UTC')))
            ->setEnabled($enabled);
        $this->scheduledRepository->save($scheduled);

        return $scheduled;
    }

    public function testListDataflows(): void
    {
        $this->createScheduled('Daily import');
        $this->createScheduled('Disabled import', false);

        $all = $this->tools->listDataflows();
        $this->assertCount(2, $all['scheduled_dataflows']);

        $enabled = $this->tools->listDataflows(enabled: true);
        $this->assertCount(1, $enabled['scheduled_dataflows']);
        $this->assertSame('Daily import', $enabled['scheduled_dataflows'][0]['label']);
        $this->assertSame(['file' => 'daily.csv'], $enabled['scheduled_dataflows'][0]['options']);
        $this->assertSame('2026-02-01T03:00:00+00:00', $enabled['scheduled_dataflows'][0]['next_execution']);

        $this->assertSame(
            [['type' => ImportDataflowType::class, 'label' => 'Import', 'options' => ['defined' => ['file', 'mode'], 'required' => ['file']]]],
            $all['dataflow_types'],
        );
    }

    public function testListExecutionsFiltersAndPaginates(): void
    {
        $scheduled = $this->createScheduled('Daily import');
        $this->createJob('Scheduled run', Job::STATUS_COMPLETED, $scheduled->getId());
        $this->createJob('Oneshot run', Job::STATUS_CRASHED);
        $this->createJob('Another oneshot', Job::STATUS_PENDING);

        $this->assertCount(3, $this->tools->listExecutions()['executions']);
        $this->assertCount(1, $this->tools->listExecutions(scheduledDataflowId: $scheduled->getId())['executions']);
        $this->assertCount(2, $this->tools->listExecutions(oneshotOnly: true)['executions']);

        $crashed = $this->tools->listExecutions(status: 'crashed')['executions'];
        $this->assertCount(1, $crashed);
        $this->assertSame('crashed', $crashed[0]['status']);
        $this->assertSame(42, $crashed[0]['duration_seconds']);
        $this->assertSame('2026-01-01T10:00:00+00:00', $crashed[0]['requested_date']);

        $page = $this->tools->listExecutions(page: 1, limit: 2);
        $this->assertCount(2, $page['executions']);
        $this->assertTrue($page['has_more']);
        $last = $this->tools->listExecutions(page: 2, limit: 2);
        $this->assertCount(1, $last['executions']);
        $this->assertFalse($last['has_more']);
    }

    public function testListExecutionsRejectsUnknownStatus(): void
    {
        $this->expectException(ToolCallException::class);

        $this->tools->listExecutions(status: 'nope');
    }

    public function testGetExecutionSearchesTheLog(): void
    {
        $job = $this->createJob('Run', exceptions: ["line 1\nline 2 ERROR boom\nline 3", 'second entry']);

        $detail = $this->tools->getExecution($job->getId());
        $this->assertSame('Run', $detail['execution']['label']);
        $this->assertSame(['file' => 'a.csv'], $detail['execution']['options']);
        $this->assertSame(2, $detail['execution']['exceptions_count']);
        $this->assertStringContainsString('line 2 ERROR boom', $detail['log']['text']);

        $found = $this->tools->getExecution($job->getId(), search: 'error', contextLines: 1);
        $this->assertSame(1, $found['log']['returned_matches']);
        $this->assertSame("line 1\nline 2 ERROR boom\nline 3", $found['log']['matches'][0]['text']);
    }

    public function testGetExecutionRejectsInvalidRegexAndUnknownId(): void
    {
        $job = $this->createJob('Run', exceptions: ['a']);

        try {
            $this->tools->getExecution($job->getId(), search: '(oops', regex: true);
            $this->fail('An invalid regex must be rejected.');
        } catch (ToolCallException) {
        }

        $this->expectException(ToolCallException::class);
        $this->tools->getExecution(9999);
    }

    public function testRunDataflowRequiresConfirmation(): void
    {
        $first = $this->tools->runDataflow(type: ImportDataflowType::class, options: '{"file": "x.csv"}', label: 'Manual import');

        $this->assertSame('confirmation_required', $first['status']);
        $this->assertSame(['file' => 'x.csv'], $first['summary']['options']);
        $this->assertSame([], $this->tools->listExecutions()['executions'], 'Nothing must be created before the confirmation.');

        $bad = $this->tools->runDataflow(type: ImportDataflowType::class, options: '{"file": "x.csv"}', label: 'Manual import', confirmationToken: 'forged');
        $this->assertSame('confirmation_required', $bad['status']);
        $this->assertSame([], $this->tools->listExecutions()['executions']);

        $second = $this->tools->runDataflow(type: ImportDataflowType::class, options: '{"file": "x.csv"}', label: 'Manual import', confirmationToken: $first['confirmation_token']);
        $this->assertSame('queued', $second['status']);

        $executions = $this->tools->listExecutions()['executions'];
        $this->assertCount(1, $executions);
        $this->assertSame($second['execution_id'], $executions[0]['id']);
        $this->assertSame('pending', $executions[0]['status']);

        $job = $this->jobRepository->find($second['execution_id']);
        $this->assertSame(['file' => 'x.csv'], $job->getOptions());
        $this->assertNull($job->getScheduledDataflowId());
    }

    public function testConfirmationTokenCannotBeReusedWithOtherOptions(): void
    {
        $first = $this->tools->runDataflow(type: ImportDataflowType::class, options: '{"file": "x.csv"}', label: 'Manual import');

        $second = $this->tools->runDataflow(type: ImportDataflowType::class, options: '{"file": "other.csv"}', label: 'Manual import', confirmationToken: $first['confirmation_token']);

        $this->assertSame('confirmation_required', $second['status']);
        $this->assertSame([], $this->tools->listExecutions()['executions']);
    }

    public function testRunScheduledDataflowReusesItsTypeAndOptions(): void
    {
        $scheduled = $this->createScheduled('Daily import');

        $first = $this->tools->runDataflow(scheduledDataflowId: $scheduled->getId());
        $this->assertSame('confirmation_required', $first['status']);
        $result = $this->tools->runDataflow(scheduledDataflowId: $scheduled->getId(), confirmationToken: $first['confirmation_token']);

        $job = $this->jobRepository->find($result['execution_id']);
        $this->assertSame('Manual Daily import', $job->getLabel());
        $this->assertSame(['file' => 'daily.csv'], $job->getOptions());
        $this->assertSame($scheduled->getId(), $job->getScheduledDataflowId());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidRunArguments(): iterable
    {
        $type = ImportDataflowType::class;

        yield 'no target' => [[]];
        yield 'unknown scheduled dataflow' => [['scheduledDataflowId' => 999]];
        yield 'scheduled id with type' => [['scheduledDataflowId' => 1, 'type' => $type]];
        yield 'unknown type' => [['type' => 'Unknown\\Type', 'label' => 'x']];
        yield 'invalid json' => [['type' => $type, 'label' => 'x', 'options' => '{file: x']];
        yield 'json list' => [['type' => $type, 'label' => 'x', 'options' => '["a"]']];
        yield 'json scalar' => [['type' => $type, 'label' => 'x', 'options' => '"a"']];
        yield 'missing required option' => [['type' => $type, 'label' => 'x', 'options' => '{}']];
        yield 'unknown option' => [['type' => $type, 'label' => 'x', 'options' => '{"file": "a", "nope": 1}']];
        yield 'invalid option value' => [['type' => $type, 'label' => 'x', 'options' => '{"file": "a", "mode": "bad"}']];
        yield 'invalid label' => [['type' => $type, 'label' => 'bad;label', 'options' => '{"file": "a"}']];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('invalidRunArguments')]
    public function testRunDataflowRejectsInvalidArguments(array $arguments): void
    {
        $this->createScheduled('Daily import');

        try {
            $this->tools->runDataflow(...$arguments);
            $this->fail('The arguments must be rejected.');
        } catch (ToolCallException) {
            $this->assertSame([], $this->tools->listExecutions()['executions']);
        }
    }

    public function testPermissions(): void
    {
        $this->granted = [];
        $job = $this->createJob('Run');

        foreach ([
            fn () => $this->tools->listDataflows(),
            fn () => $this->tools->listExecutions(),
            fn () => $this->tools->getExecution($job->getId()),
            fn () => $this->tools->runDataflow(type: ImportDataflowType::class, options: '{"file": "a"}', label: 'x'),
        ] as $call) {
            try {
                $call();
                $this->fail('The tool must be denied.');
            } catch (ToolCallException $e) {
                $this->assertStringContainsString('permission', $e->getMessage());
            }
        }
    }

    public function testViewPermissionIsNotEnoughToRun(): void
    {
        $this->granted = ['view'];

        $this->assertArrayHasKey('executions', $this->tools->listExecutions());

        $this->expectException(ToolCallException::class);
        $this->tools->runDataflow(type: ImportDataflowType::class, options: '{"file": "a"}', label: 'x');
    }
}

class ImportDataflowType extends AbstractDataflowType
{
    public function getLabel(): string
    {
        return 'Import';
    }

    protected function configureOptions(OptionsResolver $optionsResolver): void
    {
        $optionsResolver->setRequired('file');
        $optionsResolver->setDefined('mode');
        $optionsResolver->setAllowedValues('mode', ['full', 'delta']);
    }

    protected function buildDataflow(DataflowBuilder $builder, array $options): void
    {
    }
}

/**
 * `find()` of the dataflow repositories relies on `rowCount()` of a SELECT, which is not supported by SQLite.
 */
class SqliteJobRepository extends JobRepository
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct($db);
    }

    public function find(int $jobId)
    {
        $row = $this->db->createQueryBuilder()->select('*')->from('cr_dataflow_job')->where('id = :id')->setParameter('id', $jobId, ParameterType::INTEGER)->executeQuery()->fetchAssociative();
        if ($row === false) {
            return null;
        }

        return Job::createFromArray(self::convert($row, ['requested_date', 'start_time', 'end_time'], ['options', 'exceptions']));
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $dates
     * @param list<string>         $jsons
     *
     * @return array<string, mixed>
     */
    public static function convert(array $row, array $dates, array $jsons): array
    {
        foreach ($dates as $key) {
            $row[$key] = $row[$key] === null ? null : new \DateTime($row[$key], new \DateTimeZone('UTC'));
        }
        foreach ($jsons as $key) {
            $row[$key] = is_string($row[$key]) ? json_decode($row[$key], true) : $row[$key];
        }

        return $row;
    }
}

class SqliteScheduledDataflowRepository extends ScheduledDataflowRepository
{
    public function __construct(private readonly Connection $db)
    {
        parent::__construct($db);
    }

    public function find(int $scheduleId): ?ScheduledDataflow
    {
        $row = $this->db->createQueryBuilder()->select('*')->from('cr_dataflow_scheduled')->where('id = :id')->setParameter('id', $scheduleId, ParameterType::INTEGER)->executeQuery()->fetchAssociative();
        if ($row === false) {
            return null;
        }
        $row['enabled'] = (bool) $row['enabled'];

        return ScheduledDataflow::createFromArray(SqliteJobRepository::convert($row, ['next'], ['options']));
    }
}
