<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Mcp;

use CodeRhapsodie\DataflowBundle\Entity\Job;
use CodeRhapsodie\DataflowBundle\Registry\DataflowTypeRegistryInterface;
use CodeRhapsodie\IbexaDataflowBundle\Gateway\JobGateway;
use CodeRhapsodie\IbexaDataflowBundle\Gateway\ScheduledDataflowGateway;
use CodeRhapsodie\IbexaDataflowBundle\Log\JobLogReader;
use CodeRhapsodie\IbexaDataflowBundle\Log\LogSearcher;
use Ibexa\Contracts\Mcp\Attribute\McpTool;
use Ibexa\Contracts\Mcp\McpCapabilityInterface;
use Ibexa\Core\MVC\Symfony\Security\Authorization\Attribute;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * MCP tools to list dataflows, browse their executions and queue a new execution.
 *
 * Tools run as the authenticated MCP user: the `ibexa_dataflow` policy is checked on each call
 * (`view` to read, `edit` to run).
 */
final readonly class DataflowCapabilities implements McpCapabilityInterface
{
    public const int MAX_PAGE_SIZE = 50;
    public const int MAX_CONTEXT_LINES = 20;
    public const int MAX_MATCHES = 50;

    private const array STATUSES = [
        'pending' => Job::STATUS_PENDING,
        'running' => Job::STATUS_RUNNING,
        'completed' => Job::STATUS_COMPLETED,
        'queued' => Job::STATUS_QUEUED,
        'crashed' => Job::STATUS_CRASHED,
    ];

    public function __construct(
        private ScheduledDataflowGateway $scheduledDataflowGateway,
        private JobGateway $jobGateway,
        private DataflowTypeRegistryInterface $registry,
        private JobLogReader $logReader,
        private LogSearcher $logSearcher,
        private RunConfirmation $confirmation,
        private DataflowOptionsInspector $optionsInspector,
        private AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * List the existing dataflows: the scheduled dataflows and the available dataflow types.
     *
     * @param bool|null   $enabled Only return scheduled dataflows that are enabled (true) or disabled (false)
     * @param string|null $type    Only return scheduled dataflows of this dataflow type (FQCN)
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'ibexa_dataflow_list_dataflows',
        title: 'List dataflows',
        description: 'List the scheduled dataflows (id, label, type, frequency, next execution, enabled, options) and the available dataflow types with the names of the options they accept ("defined") and require ("required"). Any available dataflow type can be run, scheduled or not.',
        annotations: new ToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false),
    )]
    public function listDataflows(?bool $enabled = null, ?string $type = null): array
    {
        $this->assertGranted('view');

        $scheduled = [];
        foreach ($this->scheduledDataflowGateway->getListQueryForAdmin()->fetchAllAssociative() as $row) {
            $isEnabled = (bool) $row['enabled'];
            if (($enabled !== null && $enabled !== $isEnabled) || ($type !== null && $type !== $row['dataflow_type'])) {
                continue;
            }

            $scheduled[] = [
                'id' => (int) $row['id'],
                'label' => $row['label'],
                'dataflow_type' => $row['dataflow_type'],
                'frequency' => $row['frequency'],
                'next_execution' => self::formatDate($row['next']),
                'enabled' => $isEnabled,
                'options' => self::decodeOptions($row['options']),
            ];
        }

        $types = [];
        foreach ($this->registry->listDataflowTypes() as $fqcn => $dataflowType) {
            $types[] = [
                'type' => $fqcn,
                'label' => $dataflowType->getLabel(),
                'options' => $this->optionsInspector->describe($dataflowType),
            ];
        }

        return ['scheduled_dataflows' => $scheduled, 'dataflow_types' => $types];
    }

    /**
     * List the executions (jobs) of the dataflows, most recent first.
     *
     * @param int|null    $scheduledDataflowId Only executions of this scheduled dataflow
     * @param bool        $oneshotOnly         Only executions that do not come from a scheduled dataflow
     * @param string|null $status              One of: pending, running, completed, queued, crashed
     * @param string|null $type                Only executions of this dataflow type (FQCN)
     * @param int         $page                Page number, starting at 1
     * @param int         $limit               Page size (max 50)
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'ibexa_dataflow_list_executions',
        title: 'List dataflow executions',
        description: 'List the executions of dataflows (id, label, type, status, dates, duration, processed items count), most recent first, with optional filters and pagination.',
        annotations: new ToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false),
    )]
    public function listExecutions(
        ?int $scheduledDataflowId = null,
        bool $oneshotOnly = false,
        ?string $status = null,
        ?string $type = null,
        int $page = 1,
        int $limit = 20,
    ): array {
        $this->assertGranted('view');

        if ($status !== null && !isset(self::STATUSES[$status])) {
            throw new ToolCallException(sprintf('Unknown status "%s", expected one of: %s.', $status, implode(', ', array_keys(self::STATUSES))));
        }

        $page = max(1, $page);
        $limit = min(max(1, $limit), self::MAX_PAGE_SIZE);

        $qb = $this->jobGateway->getListQueryForAdmin(JobGateway::FILTER_NONE, $type ?? '');
        if ($scheduledDataflowId !== null) {
            $qb->andWhere('w.scheduled_dataflow_id = :scheduled_id')->setParameter('scheduled_id', $scheduledDataflowId);
        } elseif ($oneshotOnly) {
            $qb->andWhere('w.scheduled_dataflow_id IS NULL');
        }
        if ($status !== null) {
            $qb->andWhere('w.status = :status')->setParameter('status', self::STATUSES[$status]);
        }

        // One extra row tells whether another page exists.
        $rows = $qb->setFirstResult(($page - 1) * $limit)->setMaxResults($limit + 1)->fetchAllAssociative();
        $hasMore = count($rows) > $limit;

        return [
            'executions' => array_map(self::summarizeRow(...), array_slice($rows, 0, $limit)),
            'page' => $page,
            'limit' => $limit,
            'has_more' => $hasMore,
        ];
    }

    /**
     * Get the detail of an execution, and read or search its log.
     *
     * @param int         $id           Execution id
     * @param string|null $search       Return only the log parts matching this term (case insensitive), with their context
     * @param bool        $regex        Treat "search" as a regular expression (max 200 characters)
     * @param int         $contextLines Number of lines kept before and after each match (max 20)
     * @param int         $offset       Number of matches to skip, to get the next ones
     * @param int         $limit        Maximum number of matches returned (max 50)
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'ibexa_dataflow_get_execution',
        title: 'Get a dataflow execution',
        description: 'Get the detail of an execution and its log. The log is never returned whole: without "search" the head of the log is returned, with "search" only the matching blocks with their surrounding lines are returned (use "offset" to page through the matches).',
        annotations: new ToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false),
    )]
    public function getExecution(
        int $id,
        ?string $search = null,
        bool $regex = false,
        int $contextLines = 3,
        int $offset = 0,
        int $limit = 10,
    ): array {
        $this->assertGranted('view');

        $job = $this->jobGateway->find($id);
        if ($job === null) {
            throw new ToolCallException(sprintf('Execution %d not found.', $id));
        }

        $lines = $this->logReader->lines($job);

        try {
            $log = ($search === null || $search === '')
                ? $this->logSearcher->head($lines)
                : $this->logSearcher->search(
                    $lines,
                    $search,
                    $regex,
                    min(max(0, $contextLines), self::MAX_CONTEXT_LINES),
                    $offset,
                    min(max(1, $limit), self::MAX_MATCHES),
                );
        } catch (\InvalidArgumentException $e) {
            throw new ToolCallException($e->getMessage(), 0, $e);
        }

        return [
            'execution' => self::summarizeJob($job) + [
                'options' => $job->getOptions(),
                'exceptions_count' => count($job->getExceptions() ?? []),
            ],
            'log' => $log,
        ];
    }

    /**
     * Queue a new execution of a dataflow, scheduled or not. It requires a confirmation from the user.
     *
     * @param int|null    $scheduledDataflowId Id of the scheduled dataflow to run (its type and options are reused). Do not set type, options and label with it.
     * @param string|null $type                Dataflow type (FQCN, see ibexa_dataflow_list_dataflows), to run a dataflow that is not scheduled
     * @param string|null $options             Options of the dataflow as a JSON object, e.g. {"file": "products.csv"}, to run a dataflow that is not scheduled. They are validated against the options the dataflow type accepts.
     * @param string|null $label               Label of the execution, to run a dataflow that is not scheduled (letters, digits and spaces)
     * @param string|null $confirmationToken   Token returned by the first call, to send back once the user has confirmed
     *
     * @return array<string, mixed>
     */
    #[McpTool(
        name: 'ibexa_dataflow_run_dataflow',
        title: 'Run a dataflow',
        description: 'Queue a one-shot execution of a dataflow, either a scheduled one (scheduledDataflowId) or any available dataflow type with JSON options (type, options, label). NEVER confirm on your own: the first call only returns a summary and a confirmation_token. Show the summary to the user, and call again with the same arguments and the token only after the user explicitly approved. The execution is queued and run by the usual job runner.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false),
    )]
    public function runDataflow(
        ?int $scheduledDataflowId = null,
        ?string $type = null,
        ?string $options = null,
        ?string $label = null,
        ?string $confirmationToken = null,
    ): array {
        $this->assertGranted('edit');

        if ($scheduledDataflowId !== null) {
            if ($type !== null || $options !== null || $label !== null) {
                throw new ToolCallException('"type", "options" and "label" cannot be combined with "scheduledDataflowId": the type and options of the scheduled dataflow are used.');
            }
            $scheduled = $this->scheduledDataflowGateway->find($scheduledDataflowId);
            if ($scheduled === null) {
                throw new ToolCallException(sprintf('Scheduled dataflow %d not found.', $scheduledDataflowId));
            }
            $type = $scheduled->getDataflowType();
            $decodedOptions = $scheduled->getOptions() ?? [];
            $label = 'Manual '.$scheduled->getLabel();
        } else {
            if ($type === null || $type === '' || $label === null || $label === '') {
                throw new ToolCallException('Provide either "scheduledDataflowId", or both "type" and "label" (and "options" if the dataflow needs some).');
            }
            if (preg_match('#^[[:alnum:] ]+\z#u', $label) !== 1) {
                throw new ToolCallException('The label may only contain letters, digits and spaces.');
            }
            $decodedOptions = self::decodeJsonOptions($options);
        }

        if (!$this->isKnownType((string) $type)) {
            throw new ToolCallException(sprintf('Unknown dataflow type "%s".', $type));
        }

        try {
            $this->optionsInspector->validate((string) $type, $decodedOptions);
        } catch (\InvalidArgumentException $e) {
            throw new ToolCallException($e->getMessage(), 0, $e);
        }

        $expected = $this->confirmation->create($scheduledDataflowId, (string) $type, $decodedOptions, (string) $label);
        if ($confirmationToken === null || !$this->confirmation->isValid($expected, $confirmationToken)) {
            return [
                'status' => 'confirmation_required',
                'message' => 'Nothing has been run. Show this summary to the user and ask for an explicit confirmation, then call this tool again with the same arguments and the confirmation_token.',
                'summary' => [
                    'label' => $label,
                    'dataflow_type' => $type,
                    'options' => $decodedOptions,
                    'scheduled_dataflow_id' => $scheduledDataflowId,
                ],
                'confirmation_token' => $expected,
            ];
        }

        $job = new Job();
        $job->setStatus(Job::STATUS_PENDING)
            ->setLabel($label)
            ->setDataflowType($type)
            ->setOptions($decodedOptions)
            ->setScheduledDataflowId($scheduledDataflowId)
            ->setRequestedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $this->jobGateway->save($job);

        return [
            'status' => 'queued',
            'execution_id' => $job->getId(),
            'message' => 'The execution is queued, it will be run by the job runner. Follow it with ibexa_dataflow_get_execution.',
        ];
    }

    /**
     * Decodes the options like the back office does: a JSON object, decoded before being given to the dataflow.
     *
     * @return array<mixed>
     */
    private static function decodeJsonOptions(?string $options): array
    {
        if ($options === null || trim($options) === '') {
            return [];
        }

        try {
            $decoded = json_decode($options, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new ToolCallException('"options" is not valid JSON: '.$e->getMessage(), 0, $e);
        }

        if (!is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
            throw new ToolCallException('"options" must be a JSON object, e.g. {"name": "value"}.');
        }

        return $decoded;
    }

    private function assertGranted(string $function): void
    {
        if (!$this->authorizationChecker->isGranted(new Attribute('ibexa_dataflow', $function))) {
            throw new ToolCallException(sprintf('Missing the "ibexa_dataflow/%s" permission.', $function));
        }
    }

    private function isKnownType(string $type): bool
    {
        try {
            $this->registry->getDataflowType($type);
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function summarizeRow(array $row): array
    {
        return self::summary(
            (int) $row['id'],
            $row['label'],
            $row['dataflow_type'],
            (int) $row['status'],
            $row['requested_date'],
            $row['start_time'],
            $row['end_time'],
            $row['count'] === null ? null : (int) $row['count'],
            $row['scheduled_dataflow_id'] === null ? null : (int) $row['scheduled_dataflow_id'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function summarizeJob(Job $job): array
    {
        return self::summary(
            (int) $job->getId(),
            $job->getLabel(),
            $job->getDataflowType(),
            $job->getStatus(),
            $job->getRequestedDate(),
            $job->getStartTime(),
            $job->getEndTime(),
            $job->getCount(),
            $job->getScheduledDataflowId(),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function summary(int $id, ?string $label, ?string $type, int $status, mixed $requested, mixed $start, mixed $end, ?int $count, ?int $scheduledId): array
    {
        $startDate = self::toDate($start);
        $endDate = self::toDate($end);

        return [
            'id' => $id,
            'label' => $label,
            'dataflow_type' => $type,
            'status' => array_search($status, self::STATUSES, true) ?: (string) $status,
            'requested_date' => self::formatDate($requested),
            'start_time' => self::formatDate($start),
            'end_time' => self::formatDate($end),
            'duration_seconds' => $startDate !== null && $endDate !== null ? $endDate->getTimestamp() - $startDate->getTimestamp() : null,
            'processed_count' => $count,
            'scheduled_dataflow_id' => $scheduledId,
        ];
    }

    /**
     * Dates are stored in UTC.
     */
    private static function toDate(mixed $value): ?\DateTimeImmutable
    {
        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }

        return is_string($value) && $value !== '' ? new \DateTimeImmutable($value, new \DateTimeZone('UTC')) : null;
    }

    private static function formatDate(mixed $value): ?string
    {
        return self::toDate($value)?->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
    }

    /**
     * @return array<mixed>|null
     */
    private static function decodeOptions(mixed $options): ?array
    {
        if (is_string($options)) {
            $options = json_decode($options, true);
        }

        return is_array($options) ? $options : null;
    }
}
