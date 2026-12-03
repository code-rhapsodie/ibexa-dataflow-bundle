<?php

declare(strict_types=1);

namespace CodeRhapsodie\IbexaDataflowBundle\Controller;

use CodeRhapsodie\DataflowBundle\Entity\Job;
use CodeRhapsodie\DataflowBundle\Entity\ScheduledDataflow;
use CodeRhapsodie\DataflowBundle\ExceptionsHandler\ExceptionHandlerInterface;
use CodeRhapsodie\DataflowBundle\ExceptionsHandler\NullExceptionHandler;
use CodeRhapsodie\DataflowBundle\Registry\DataflowTypeRegistryInterface;
use CodeRhapsodie\IbexaDataflowBundle\CodeRhapsodieIbexaDataflowBundle;
use CodeRhapsodie\IbexaDataflowBundle\Form\CreateOneshotType;
use CodeRhapsodie\IbexaDataflowBundle\Form\CreateScheduledType;
use CodeRhapsodie\IbexaDataflowBundle\Form\UpdateScheduledType;
use CodeRhapsodie\IbexaDataflowBundle\Gateway\ExceptionJSONDecoderAdapter;
use CodeRhapsodie\IbexaDataflowBundle\Gateway\JobGateway;
use CodeRhapsodie\IbexaDataflowBundle\Gateway\ScheduledDataflowGateway;
use CodeRhapsodie\IbexaDataflowBundle\Gateway\TransformingAdapter;
use Doctrine\DBAL\Query\QueryBuilder;
use Ibexa\Contracts\AdminUi\Controller\Controller;
use Ibexa\Contracts\Core\Ibexa;
use Ibexa\Core\MVC\Symfony\Security\Authorization\Attribute;
use Pagerfanta\Doctrine\DBAL\QueryAdapter;
use Pagerfanta\Pagerfanta;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/ibexa_dataflow')]
class DashboardController extends Controller
{
    public function __construct(
        private readonly JobGateway $jobGateway,
        private readonly ScheduledDataflowGateway $scheduledDataflowGateway,
        private readonly ExceptionHandlerInterface $exceptionHandler,
        private readonly DataflowTypeRegistryInterface $registry,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/', name: 'coderhapsodie.ibexa_dataflow.main')]
    public function main(): Response
    {
        $this->denyAccessUnlessGranted(new Attribute('ibexa_dataflow', 'view'));

        $data = [
            'product' => CodeRhapsodieIbexaDataflowBundle::PRODUCT_NAME,
            'version' => CodeRhapsodieIbexaDataflowBundle::VERSION,
            'php' => PHP_VERSION,
            'ibexa' => Ibexa::VERSION,
        ];

        return $this->render('@ibexadesign/ibexa_dataflow/Dashboard/main.html.twig', [
            'link' => 'https://www.code-rhapsodie.fr/product/redirect/'.str_replace('=', '',
                base64_encode(json_encode($data))
            ),
        ]);
    }

    #[Route(path: '/options-fields/{mode}', name: 'coderhapsodie.ibexa_dataflow.options_fields', requirements: ['mode' => 'scheduled|oneshot'], methods: ['GET'])]
    public function optionsFields(Request $request, string $mode): Response
    {
        $this->denyAccessUnlessGranted(new Attribute('ibexa_dataflow', 'view'));

        $dataflowType = $request->query->getString('dataflowType');
        if ($mode === 'scheduled') {
            $entity = new ScheduledDataflow();
            $entity->setDataflowType($dataflowType);
            $form = $this->createForm(CreateScheduledType::class, $entity);
        } else {
            $entity = new Job();
            $entity->setDataflowType($dataflowType);
            $form = $this->createForm(CreateOneshotType::class, $entity);
        }

        return $this->render('@ibexadesign/ibexa_dataflow/parts/options_row.html.twig', [
            'form' => $form->createView(),
        ]);
    }

    public function repeating(Request $request): Response
    {
        $this->denyAccessUnlessGranted(new Attribute('ibexa_dataflow', 'view'));

        $newWorkflow = new ScheduledDataflow();
        $newWorkflow->setNext(new \DateTimeImmutable()->add(new \DateInterval('PT1H')));
        $form = $this->createForm(CreateScheduledType::class, $newWorkflow, [
            'action' => $this->generateUrl('coderhapsodie.ibexa_dataflow.workflow.create'),
        ]);
        $updateForm = $this->createForm(UpdateScheduledType::class);

        $pager = $this->getPager($this->scheduledDataflowGateway->getListQueryForAdmin(), $request);

        return $this->render('@ibexadesign/ibexa_dataflow/Dashboard/repeating.html.twig', [
            'pager' => $pager,
            'avg_times' => $this->jobGateway->getAverageExecutionTimes($this->extractIds($pager)),
            'form' => $form->createView(),
            'update_form' => $updateForm->createView(),
        ]);
    }

    #[Route(path: '/repeating', name: 'coderhapsodie.ibexa_dataflow.repeating')]
    public function getRepeatingPage(Request $request): Response
    {
        $this->denyAccessUnlessGranted(new Attribute('ibexa_dataflow', 'view'));

        $pager = $this->getPager($this->scheduledDataflowGateway->getListQueryForAdmin(), $request);

        return $this->render('@ibexadesign/ibexa_dataflow/Dashboard/repeating.html.twig', [
            'pager' => $pager,
            'avg_times' => $this->jobGateway->getAverageExecutionTimes($this->extractIds($pager)),
        ]);
    }

    public function oneshot(Request $request): Response
    {
        $this->denyAccessUnlessGranted(new Attribute('ibexa_dataflow', 'view'));

        $newOneshotJob = new Job();
        $newOneshotJob->setRequestedDate(new \DateTime()->add(new \DateInterval('PT1H')));
        $form = $this->createForm(CreateOneshotType::class, $newOneshotJob, [
            'action' => $this->generateUrl('coderhapsodie.ibexa_dataflow.job.create'),
        ]);

        return $this->render('@ibexadesign/ibexa_dataflow/Dashboard/oneshot.html.twig', [
            'pager' => $this->getPager($this->jobGateway->getOneshotListQueryForAdmin(), $request, Job::class),
            'form' => $form->createView(),
        ]);
    }

    #[Route(path: '/oneshot', name: 'coderhapsodie.ibexa_dataflow.oneshot')]
    public function getOneshotPage(Request $request): Response
    {
        $this->denyAccessUnlessGranted(new Attribute('ibexa_dataflow', 'view'));

        return $this->render('@ibexadesign/ibexa_dataflow/Dashboard/oneshot.html.twig', [
            'pager' => $this->getPager($this->jobGateway->getOneshotListQueryForAdmin(), $request, Job::class),
        ]);
    }

    #[Route(path: '/history', name: 'coderhapsodie.ibexa_dataflow.history')]
    public function getHistoryPage(Request $request): Response
    {
        $this->denyAccessUnlessGranted(new Attribute('ibexa_dataflow', 'view'));
        $statusFilter = $request->query->getInt('status', JobGateway::FILTER_NONE);
        $typeFilter = $request->query->getString('type');

        $typeChoices = [['value' => '', 'label' => $this->translator->trans('coderhapsodie.ibexa_dataflow.history.filter.type.all')]];
        foreach ($this->registry->listDataflowTypes() as $type) {
            $typeChoices[] = [
                'value' => $type::class,
                'label' => $type->getLabel(),
            ];
        }

        return $this->render('@ibexadesign/ibexa_dataflow/Dashboard/history.html.twig', [
            'pager' => $this->getPager($this->jobGateway->getListQueryForAdmin($statusFilter, $typeFilter), $request, Job::class),
            'status' => $statusFilter,
            'type' => $typeFilter,
            'typeChoices' => $typeChoices,
        ]);
    }

    #[Route(path: '/history/schedule/{id}', name: 'coderhapsodie.ibexa_dataflow.history.workflow')]
    public function getHistoryForScheduled(Request $request, int $id): Response
    {
        $this->denyAccessUnlessGranted(new Attribute('ibexa_dataflow', 'view'));

        return $this->render('@ibexadesign/ibexa_dataflow/Dashboard/schedule_history.html.twig', [
            'id' => $id,
            'pager' => $this->getPager($this->jobGateway->getListQueryForScheduleAdmin($id), $request, Job::class),
        ]);
    }

    /**
     * @return array<int>
     */
    private function extractIds(Pagerfanta $pager): array
    {
        return array_map(fn (array $item) => (int) $item['id'], $pager->getCurrentPageResults());
    }

    private function getPager(QueryBuilder $query, Request $request, ?string $class = null): Pagerfanta
    {
        $adapter = new ExceptionJSONDecoderAdapter(
            new QueryAdapter($query, fn ($queryBuilder) => $queryBuilder->select('COUNT(DISTINCT id) AS total_results')
                ->resetQueryPart('orderBy')
                ->setMaxResults(1))
        );

        if ($class === Job::class && !$this->exceptionHandler instanceof NullExceptionHandler) {
            $adapter = new TransformingAdapter($adapter, function (array $value) {
                $value['exceptions'] = $this->exceptionHandler->find((int) $value['id']);

                return $value;
            });
        }

        $pager = new Pagerfanta($adapter);
        $pager->setMaxPerPage(20);
        $pager->setCurrentPage($request->query->getInt('page', 1));

        return $pager;
    }

    public function dashboard(): Response
    {
        $this->denyAccessUnlessGranted(new Attribute('ibexa_dataflow', 'view'));

        return $this->render('@ibexadesign/ibexa_dataflow/Dashboard/dashboard.html.twig', [
            'jobs' => $this->jobGateway->getListPendindOrRunning(),
            'counts' => $this->jobGateway->counts([Job::STATUS_PENDING, Job::STATUS_RUNNING, Job::STATUS_QUEUED]),
        ]);
    }
}
