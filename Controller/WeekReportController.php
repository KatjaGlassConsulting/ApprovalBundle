<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\ApprovalBundle\Controller;

use App\Entity\Customer;
use App\Entity\Team;
use App\Entity\Timesheet;
use App\Entity\User;
use App\Form\Model\DateRange;
use App\Model\DailyStatistic;
use App\Reporting\WeekByUser\WeekByUser;
use App\Repository\Query\BaseQuery;
use App\Repository\Query\TimesheetQuery;
use App\Repository\TimesheetRepository;
use App\Repository\UserRepository;
use App\Utils\DataTable;
use App\Utils\Pagination;
use DateTime;
use Doctrine\ORM\Exception\ORMException;
use KimaiPlugin\ApprovalBundle\Entity\Approval;
use KimaiPlugin\ApprovalBundle\Entity\ApprovalHistory;
use KimaiPlugin\ApprovalBundle\Entity\ApprovalStatus;
use KimaiPlugin\ApprovalBundle\Entity\ApprovalWorkdayHistory;
use KimaiPlugin\ApprovalBundle\Enumeration\ConfigEnum;
use KimaiPlugin\ApprovalBundle\Enumeration\FormEnum;
use KimaiPlugin\ApprovalBundle\Form\AddWorkdayHistoryForm;
use KimaiPlugin\ApprovalBundle\Form\SettingsForm;
use KimaiPlugin\ApprovalBundle\Form\WeekByUserForm;
use KimaiPlugin\ApprovalBundle\Form\Toolbar\ApprovalToolbarForm;
use KimaiPlugin\ApprovalBundle\Repository\ApprovalHistoryRepository;
use KimaiPlugin\ApprovalBundle\Repository\ApprovalRepository;
use KimaiPlugin\ApprovalBundle\Repository\ApprovalStatusRepository;
use KimaiPlugin\ApprovalBundle\Repository\ApprovalTimesheetRepository;
use KimaiPlugin\ApprovalBundle\Repository\ApprovalWorkdayHistoryRepository;
use KimaiPlugin\ApprovalBundle\Repository\LockdownRepository;
use KimaiPlugin\ApprovalBundle\Repository\ReportRepository;
use KimaiPlugin\ApprovalBundle\Repository\Query\ApprovalQuery;
use KimaiPlugin\ApprovalBundle\Toolbox\BreakTimeCheckToolGER;
use KimaiPlugin\ApprovalBundle\Toolbox\EmailTool;
use KimaiPlugin\ApprovalBundle\Toolbox\Formatting;
use KimaiPlugin\ApprovalBundle\Toolbox\SecurityTool;
use KimaiPlugin\ApprovalBundle\Toolbox\SettingsTool;
use Pagerfanta\Adapter\ArrayAdapter;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

#[Route(path: '/approval')]
class WeekReportController extends BaseApprovalController
{
    public function __construct(
        private SettingsTool $settingsTool,
        private SecurityTool $securityTool,
        private UserRepository $userRepository,
        private ApprovalHistoryRepository $approvalHistoryRepository,
        private ApprovalRepository $approvalRepository,
        private ApprovalWorkdayHistoryRepository $approvalWorkdayHistoryRepository,
        private Formatting $formatting,
        private TimesheetRepository $timesheetRepository,
        private ApprovalTimesheetRepository $approvalTimesheetRepository,
        private ApprovalStatusRepository $approvalStatusRepository,
        private LockdownRepository $lockdownRepository,
        private BreakTimeCheckToolGER $breakTimeCheckToolGER,
        private EmailTool $emailTool,
        private ReportRepository $reportRepository,
        private TranslatorInterface $translator
    ) {
    }

    #[Route(path: '/week_by_user', name: 'approval_bundle_report', methods: ['GET', 'POST'])]
    public function weekByUser(Request $request): Response
    {
        $users = $this->getUsers();
        $firstUser = empty($users) ? $this->getUser() : $users[0];
        $dateTimeFactory = $this->getDateTimeFactory($firstUser);

        $values = new WeekByUser();
        $values->setUser($firstUser);
        $values->setDate($dateTimeFactory->getStartOfWeek());

        $form = $this->createFormForGetRequest(WeekByUserForm::class, $values, [
            'timezone' => $dateTimeFactory->getTimezone()->getName(),
            'start_date' => $values->getDate(),
            'users' => $users,
        ]);

        $form->submit($request->query->all(), false);

        if ($values->getUser() === null) {
            $values->setUser($firstUser);
        }

        if ($values->getDate() === null) {
            $values->setDate($dateTimeFactory->getStartOfWeek());
        }

        $start = $dateTimeFactory->getStartOfWeek($values->getDate());
        $end = $dateTimeFactory->getEndOfWeek($values->getDate());
        $selectedUser = $values->getUser();
        $startWeek = $values->getDate();

        $previous = clone $start;
        $previous->modify('-1 week');

        $next = clone $start;
        $next->modify('+1 week');

        $approvals = $this->approvalRepository->findApprovalForUser($selectedUser, $start, $end);
        $data = $this->reportRepository->getDailyStatistic($selectedUser, $start, $end);
        $status = '';
        if ($approvals) {
            $approvalHistory = $this->approvalHistoryRepository->findLastStatus($approvals->getId());
            if ($approvalHistory !== null) {
                $status = $approvalHistory->getStatus()->getName();
            }
            $expectedDuration = $approvals->getExpectedDuration();
        } else {
            $expectedDuration = $this->approvalRepository->calculateExpectedDurationByUserAndDate($selectedUser, $start, $end);
        }

        [$timesheets, $errors] = $this->getTimesheets($selectedUser, $start, $end);

        $selectedUserSundayIssue = $selectedUser->isFirstDayOfWeekSunday();
        $currentUserSundayIssue = $this->getUser()->isFirstDayOfWeekSunday();

        $overtimeDuration = null;
        if ($this->settingsTool->isOvertimeCheckActive()) {
            // use actual year display, in case of "starting", use first approval date
            $overtimeDuration = $this->approvalRepository->getExpectedActualDurationsForYear($selectedUser, $end);
        }

        $canManageHimself = $this->canManageHimself();

        $renderParams = [
            'approve' => $this->parseToHistoryView($selectedUser, $startWeek),
            'week' => $this->formatting->parseDate($startWeek instanceof DateTime ? $startWeek : new DateTime($startWeek)),
            'box_id' => 'user-week-report-box',
            'form' => $form->createView(),
            'days' => new DailyStatistic($start, $end, $selectedUser),
            'rows' => $data,
            'user' => $selectedUser,
            'current' => $start,
            'next' => $next,
            'previous' => $previous,
            'approveId' => empty($approvals) ? 0 : $approvals->getId(),
            'status' => $status,
            'current_tab' => 'weekly_report',
            'canManageHimself' => $canManageHimself,
            'currentUser' => $this->getUser()->getId(),
            'yearDuration' => $overtimeDuration,
            'isSuperAdmin' => $this->getUser()->isSuperAdmin(),
            'warningNoUsers' => empty($users),
            'errors' => $errors,
            'timesheet' => $timesheets,
            'approvePreviousWeeksMessage' => $this->approvalRepository->getNextApproveWeek($selectedUser),
            'selectedUserSundayIssue' => $selectedUserSundayIssue,
            'currentUserSundayIssue' => $currentUserSundayIssue
        ];

        if ($this->settingsTool->getBooleanConfiguration(ConfigEnum::APPROVAL_EXPECTED_DURATION_NY, true)) {
            $renderParams['expectedDuration'] = $expectedDuration;
        }

        return $this->render('@Approval/report_by_user.html.twig', $renderParams + $this->getDefaultTemplateParams($this->settingsTool));
    }

    #[Route(path: '/to_approve', name: 'approval_bundle_to_approve', methods: ['GET', 'POST'])]
    #[IsGranted(new Expression("is_granted('view_team_approval') or is_granted('view_all_approval')"))]
    public function toApprove(ApprovalQuery $query, Request $request): Response
    {
        $form = $this->getToolbarForm($query);
        if ($this->handleSearch($form, $request)) {
            return $this->redirectToRoute('approval_bundle_to_approve');
        }

        [$allRows, $pastRows, $currentRows, $futureRows, $warningNoUsers] = $this->findToApproveRows($query);

        $allRowsDataTable = new DataTable('approval_all_entries', $query);
        $allRowsDataTable->deactivateConfiguration();
        $allRowsDataTable->addColumn("user");
        $allRowsDataTable->addColumn("week");
        $allRowsDataTable->addColumn("status");
        $allRowsDataTable->addColumn("actions", ['class' => 'actions alwaysVisible']);

        $allRowsAdapter = new ArrayAdapter($allRows);
        $allRowsPagination = new Pagination($allRowsAdapter);
        $allRowsDataTable->setPagination($allRowsPagination);
        $allRowsDataTable->setSearchForm($form);

        $approvableRows = $this->filterApprovableRows(array_merge($pastRows, $currentRows, $futureRows));

        return $this->render('@Approval/to_approve.html.twig', [
            'current_tab' => 'to_approve',
            'all_rows_datatable' => $allRowsDataTable,
            'past_rows' => $pastRows,
            'current_rows' => $currentRows,
            'future_rows' => $futureRows,
            'warningNoUsers' => $warningNoUsers,
            'auto_approve_form' => $this->createAutoApproveForm(array_column($approvableRows, 'approvalId'))->createView(),
            'auto_approve_count' => \count($approvableRows)
        ] + $this->getDefaultTemplateParams($this->settingsTool));
    }

    /**
     * Approves the weeks that were displayed in the "to approve" table, but only if they are still submitted
     * and belong to a user the current user is allowed to approve.
     */
    #[Route(path: '/to_approve/auto_approve', name: 'approval_bundle_to_approve_auto_approve', methods: ['POST'])]
    #[IsGranted(new Expression("is_granted('view_team_approval') or is_granted('view_all_approval')"))]
    public function autoApprove(Request $request): RedirectResponse
    {
        $form = $this->createAutoApproveForm();
        $form->handleRequest($request);

        if (!$form->isSubmitted() || !$form->isValid()) {
            $this->flashError('action.csrf.error');

            return $this->redirectToRoute('approval_bundle_to_approve', $request->query->all());
        }

        $allowedUserIds = array_map(fn(User $user) => $user->getId(), $this->getApprovableUsers());
        $currentUserId = $this->getUser()->getId();
        $canManageHimself = $this->canManageHimself();

        $approved = 0;
        $notApproved = [];
        $lockdownApprovals = [];

        foreach ($this->getSubmittedApprovalIds($form) as $approvalId) {
            $approval = $this->approvalRepository->find($approvalId);

            if (null === $approval) {
                continue;
            }

            $userId = $approval->getUser()->getId();

            // the form data is user input, so the approval has to be validated again
            if (!\in_array($userId, $allowedUserIds, true) || (!$canManageHimself && $userId === $currentUserId)) {
                continue;
            }

            $lastStatus = $this->approvalHistoryRepository->findLastStatus($approval->getId());
            if (null === $lastStatus || $lastStatus->getStatus()->getName() !== ApprovalStatus::SUBMITTED) {
                continue;
            }

            if ($this->hasBreakTimeIssues($approval)) {
                $notApproved[] = $approval->getUser()->getDisplayName() . ' (' . $this->formatting->parseDate($approval->getStartDate()) . ')';
                continue;
            }

            $this->approveApproval($approval);
            $lockdownApprovals[$userId] = $approval;
            $approved++;
        }

        foreach ($lockdownApprovals as $approval) {
            $this->lockdownRepository->updateLockWeek($approval, $this->approvalRepository);
        }

        if ($approved > 0) {
            $this->addFlash('success', $this->translator->trans('success.auto_approve', ['%count%' => $approved]));
        }

        if ([] !== $notApproved) {
            $this->addFlash('warning', $this->translator->trans('warning.auto_approve_failed', ['%weeks%' => implode(', ', $notApproved)]));
        }

        return $this->redirectToRoute('approval_bundle_to_approve', $request->query->all());
    }

    /**
     * @return array<int>
     */
    private function getSubmittedApprovalIds(FormInterface $form): array
    {
        $submitted = (string) $form->get('approvals')->getData();

        $result = [];
        foreach (explode(',', $submitted) as $approvalId) {
            $approvalId = trim($approvalId);
            if (ctype_digit($approvalId)) {
                $result[] = (int) $approvalId;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * Returns all rows of the "to approve" table, already filtered and sorted by the given query.
     *
     * @return array{0: array, 1: array, 2: array, 3: array, 4: bool}
     */
    private function findToApproveRows(ApprovalQuery $query): array
    {
        $users = $this->getApprovableUsers();

        $warningNoUsers = false;
        if (empty($users)) {
            $warningNoUsers = true;
            $users = [$this->getUser()];
        }

        $allRows = $this->approvalRepository->findAllWeek($users);

        if ($this->settingsTool->getBooleanConfiguration(ConfigEnum::APPROVAL_HIDE_APPROVED_NY, false)) {
            $allRows = $this->approvalRepository->filterWeeksNotApproved($allRows);
        }

        $selectedUsers = $query->getUsers();
        if (!empty($selectedUsers)) {
            $selectedUserIds = array_map(fn(User $user) => $user->getId(), $selectedUsers);
            $allRows = array_filter(
                $allRows,
                function ($row) use ($selectedUserIds) {
                    return in_array($row['userId'], $selectedUserIds);
                }
            );
        }

        $dateRange = $query->getDateRange();
        if ($dateRange !== null && $dateRange->getBegin() !== null && $dateRange->getEnd() !== null) {
            $begin = $dateRange->getBegin();
            $end = $dateRange->getEnd();

            $allRows = array_filter(
                $allRows,
                function ($row) use ($begin, $end) {
                    $weekStart = $row['week']->value;
                    $weekEnd = (clone $weekStart)->modify('+6 days');
                    return ($weekStart >= $begin && $weekStart <= $end) ||
                        ($weekEnd >= $begin && $weekEnd <= $end);
                }
            );
        }

        $selectedStatus = $query->getStatus();
        if (!empty($selectedStatus)) {
            $allRows = array_filter(
                $allRows,
                function ($row) use ($selectedStatus) {
                    return in_array($row['status'], $selectedStatus);
                }
            );
        }

        $searchTerm = $query->getSearchTerm();
        if ($searchTerm !== null && !empty($searchTerm->getSearchTerm())) {

            $searchParts = $searchTerm->getParts();

            $allRows = array_filter(
                $allRows,
                function ($row) use ($searchParts) {
                    foreach ($searchParts as $part) {
                        $term = mb_strtolower($part->getTerm());
                        $matchedInRow = false;

                        $userName = mb_strtolower($row['user']);
                        if (str_contains($userName, $term)) {
                            $matchedInRow = true;
                        }

                        $weekLabel = mb_strtolower($row['week']->label ?? '');
                        if (str_contains($weekLabel, $term)) {
                            $matchedInRow = true;
                        }

                        $status = mb_strtolower($row['status']);
                        if (str_contains($status, $term)) {
                            $matchedInRow = true;
                        }

                        if (!$matchedInRow) {
                            return false;
                        }
                    }
                    return true;
                }
            );
        }

        $allRows = $this->sortArrayByQuery($allRows, $query);

        $pastRows = [];
        $currentRows = [];
        $futureRows = [];
        $currentWeek = (new DateTime('now'))->modify('next monday')->modify('-2 week')->format('Y-m-d');
        $futureWeek = (new DateTime('now'))->modify('next monday')->modify('-1 week')->format('Y-m-d');
        foreach ($allRows as $row) {
            if ($row['startDate'] >= $futureWeek) {
                $futureRows[] = $row;
            } elseif ($row['startDate'] >= $currentWeek) {
                $currentRows[] = $row;
            } else {
                $pastRows[] = $row;
            }
        }
        $pastRows = $this->approvalRepository->filterPastWeeksNotApproved($pastRows);

        return [$allRows, $pastRows, $currentRows, $futureRows, $warningNoUsers];
    }

    /**
     * @param array<int, array> $rows
     * @return array<int, array>
     */
    private function filterApprovableRows(array $rows): array
    {
        $currentUserId = $this->getUser()->getId();
        $canManageHimself = $this->canManageHimself();

        return array_values(array_filter($rows, function (array $row) use ($currentUserId, $canManageHimself) {
            if ($row['status'] !== ApprovalStatus::SUBMITTED || !isset($row['approvalId'])) {
                return false;
            }

            return $canManageHimself || $row['userId'] !== $currentUserId;
        }));
    }

    /**
     * Same rule as in the weekly report: only admins and teamleads with the self approve setting may approve their own weeks.
     */
    private function canManageHimself(): bool
    {
        return $this->securityTool->canViewAllApprovals()
            || ($this->securityTool->canViewTeamApprovals()
                && $this->settingsTool->getConfiguration(ConfigEnum::APPROVAL_TEAMLEAD_SELF_APPROVE_NY) == '1');
    }

    /**
     * @return array<User>
     */
    private function getApprovableUsers(): array
    {
        if ($this->settingsTool->getConfiguration(ConfigEnum::APPROVAL_TEAMLEAD_SELF_APPROVE_NY) == '1') {
            return $this->getUsers(true);
        }

        return $this->getUsers(false);
    }

    /**
     * Checks the exact same week that is rendered in the weekly report (linked with the start date
     * of the approval), so a week can only fail here when the approver can see the issues there.
     */
    private function hasBreakTimeIssues(Approval $approval): bool
    {
        $dateTimeFactory = $this->getDateTimeFactory($approval->getUser());
        [, $errors] = $this->getTimesheets(
            $approval->getUser(),
            $dateTimeFactory->getStartOfWeek($approval->getStartDate()),
            $dateTimeFactory->getEndOfWeek($approval->getStartDate())
        );

        return [] !== array_filter($errors);
    }

    /**
     * Approves the given approval without any further validation, the caller has to ensure the current status.
     */
    private function approveApproval(Approval $approval): void
    {
        $history = new ApprovalHistory();
        $history->setUser($this->getUser());
        $history->setApproval($approval);
        $history->setDate(new DateTime());
        $history->setStatus($this->approvalStatusRepository->findOneBy(['name' => ApprovalStatus::APPROVED]));
        $historyList = $approval->getHistory();
        $historyList[] = $history;
        $approval->setHistory($historyList);
        $this->approvalHistoryRepository->persistFlush($history);

        if ($this->settingsTool->getBooleanConfiguration(ConfigEnum::APPROVAL_MAIL_ACTION_NY, true)) {
            $this->emailTool->sendStatusChangedEmail(
                $approval,
                $this->getUser()->getDisplayName(),
                $this->approvalRepository->getUrl((string) $approval->getUser()->getId(), $approval->getStartDate()->format('Y-m-d'))
            );
        }
    }

    /**
     * @param array<int, int|string> $approvalIds ids of the approvals which can be approved, rendered as hidden field
     * @return FormInterface<mixed>
     */
    private function createAutoApproveForm(array $approvalIds = []): FormInterface
    {
        return $this->createFormBuilder(null, [
            'action' => $this->generateUrl('approval_bundle_to_approve_auto_approve'),
            'method' => 'POST',
        ])->add('approvals', HiddenType::class, [
            'label' => false,
            'data' => implode(',', $approvalIds),
        ])->getForm();
    }

    protected function getToolbarForm(ApprovalQuery $query): FormInterface
    {
        return $this->createSearchForm(ApprovalToolbarForm::class, $query, [
            'action' => $this->generateUrl('approval_bundle_to_approve', [
                'page' => $query->getPage(),
            ]),
            'timezone' => $this->getDateTimeFactory()->getTimezone()->getName(),
        ]);
    }

    private function sortArrayByQuery(array $rows, ApprovalQuery $query): array
    {
        $orderBy = $query->getOrderBy();
        $order = $query->getOrder();

        if (!$orderBy || !in_array($orderBy, ['user', 'week', 'status'])) {
            return $rows;
        }

        usort($rows, function ($a, $b) use ($orderBy, $order) {

            $sortFields = match ($orderBy) {
                'user' => ['user', 'week', 'status'],
                'week' => ['week', 'user', 'status'],
                'status' => ['status', 'user', 'week'],
            };

            foreach ($sortFields as $field) {
                $valueA = $a[$field];
                $valueB = $b[$field];

                if (is_object($valueA)) {
                    $valueA = $valueA->value ?? (string) $valueA;
                }
                if (is_object($valueB)) {
                    $valueB = $valueB->value ?? (string) $valueB;
                }

                if ($valueA === $valueB) {
                    continue;
                }

                $comparison = $valueA < $valueB ? -1 : 1;

                if ($field === $orderBy && $order === 'DESC') {
                    return -$comparison;
                }

                return $comparison;
            }

            return 0;
        });

        return $rows;
    }

    #[Route(path: '/settings', name: 'approval_bundle_settings', methods: ['GET', 'POST'])]
    public function settings(Request $request): Response
    {
        return $this->render('@Approval/settings.html.twig', [
            'current_tab' => 'settings',
            'form' => $this->createSettingsForm($request),
            'warningNoUsers' => empty($this->getUsers())
        ] + $this->getDefaultTemplateParams($this->settingsTool));
    }

    #[Route(path: '/settings_workday_history', name: 'approval_bundle_settings_workday', methods: ['GET', 'POST'])]
    public function settingsWorkdayHistory(Request $request): Response
    {
        $workdayHistory = $this->approvalWorkdayHistoryRepository->findAll();

        return $this->render('@Approval/settings_workday_history.html.twig', [
            'current_tab' => 'settings_workday_history',
            'workdayHistory' => $workdayHistory,
        ] + $this->getDefaultTemplateParams($this->settingsTool));
    }

    #[Route(path: '/create_workday_history', name: 'approval_create_workday_history', methods: ['GET', 'POST'])]
    public function createWorkdayHistory(Request $request): Response
    {
        $users = $this->userRepository->findAll();

        $form = $this->createForm(AddWorkdayHistoryForm::class, $users, [
            'action' => $this->generateUrl('approval_create_workday_history'),
            'method' => 'POST'
        ]);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $workdayHistory = new ApprovalWorkdayHistory();

                $workdayHistory->setUserId($form->getData()['user']);
                $workdayHistory->setMonday($form->getData()['monday']);
                $workdayHistory->setTuesday($form->getData()['tuesday']);
                $workdayHistory->setWednesday($form->getData()['wednesday']);
                $workdayHistory->setThursday($form->getData()['thursday']);
                $workdayHistory->setFriday($form->getData()['friday']);
                $workdayHistory->setSaturday($form->getData()['saturday']);
                $workdayHistory->setSunday($form->getData()['sunday']);
                $workdayHistory->setValidTill($form->getData()['validTill']);

                $this->approvalWorkdayHistoryRepository->save($workdayHistory, true);
                $this->approvalTimesheetRepository->updateDaysOff($form->getData()['user']);
                $this->approvalRepository->updateExpectedActualDurationForUser($form->getData()['user']);
                $this->flashSuccess('action.update.success');

                return $this->redirectToRoute('approval_bundle_settings_workday');
            } catch (ORMException $e) {
                $this->flashUpdateException($e);
            }
        }

        return $this->render('@Approval/add_workday_history.html.twig', [
            'title' => 'title.add_workday_history',
            'form' => $form->createView()
        ]);
    }

    #[Route(path: '/deleteWorkdayHistory', name: 'delete_workday_history', methods: ['GET'])]
    public function deleteWorkdayHistoryAction(Request $request): Response
    {
        $entryId = $request->get('entryId');

        $workdayHistory = $this->approvalWorkdayHistoryRepository->find($entryId);
        if ($workdayHistory) {
            $user = $workdayHistory->getUser();

            $this->approvalWorkdayHistoryRepository->remove($workdayHistory, true);
            $this->approvalTimesheetRepository->updateDaysOff($user);
            $this->approvalRepository->updateExpectedActualDurationForUser($user);
        }

        return $this->redirectToRoute('approval_bundle_settings_workday');
    }

    private function createSettingsForm(Request $request): FormView
    {
        $form = $this->createForm(SettingsForm::class);

        $form->handleRequest($request);

        if ($form->isSubmitted()) {
            $data = $form->getData();
            $this->settingsTool->setConfiguration(ConfigEnum::META_FIELD_EMAIL_LINK_URL, $data[FormEnum::EMAIL_LINK_URL]);
            $this->settingsTool->setConfiguration(ConfigEnum::APPROVAL_WORKFLOW_START, $data[FormEnum::WORKFLOW_START]);
            $this->settingsTool->setConfiguration(ConfigEnum::APPROVAL_OVERTIME_NY, $data[FormEnum::OVERTIME_NY]);
            $this->settingsTool->setConfiguration(ConfigEnum::APPROVAL_BREAKCHECKS_NY, $data[FormEnum::BREAKCHECKS_NY]);
            $this->settingsTool->setConfiguration(ConfigEnum::APPROVAL_INCLUDE_ADMIN_NY, $data[FormEnum::INCLUDE_ADMIN_NY]);
            $this->settingsTool->setConfiguration(ConfigEnum::APPROVAL_TEAMLEAD_SELF_APPROVE_NY, $data[FormEnum::TEAMLEAD_SELF_APPROVE_NY]);
            $this->settingsTool->setConfiguration(ConfigEnum::CUSTOMER_FOR_FREE_DAYS, $this->collectCustomerForFreeDays($data));
            $this->settingsTool->setConfiguration(ConfigEnum::APPROVAL_MAIL_SUBMITTED_NY, $data[FormEnum::MAIL_SUBMITTED_NY]);
            $this->settingsTool->setConfiguration(ConfigEnum::APPROVAL_MAIL_ACTION_NY, $data[FormEnum::MAIL_ACTION_NY]);
            $this->settingsTool->setConfiguration(ConfigEnum::APPROVAL_EXPECTED_DURATION_NY, $data[FormEnum::EXPECTED_DURATION_NY]);
            $this->settingsTool->setConfiguration(ConfigEnum::APPROVAL_HIDE_APPROVED_NY, $data[FormEnum::HIDE_APPROVED_NY]);

            $this->flashSuccess('action.update.success');
        }

        return $form->createView();
    }

    private function getUsers(bool $includeOwnForTeam = true): array
    {
        if ($this->canManageAllPerson()) {
            $users = $this->userRepository->findAll();
        } elseif ($this->canManageTeam()) {
            $users = [];
            $user = $this->getUser();
            /** @var Team $team */
            foreach ($user->getTeams() as $team) {
                if (\in_array($user, $team->getTeamleads())) {
                    array_push($users, ...$team->getUsers());
                } else {
                    $users[] = $user;
                }
            }

            if (empty($users)) {
                $users = [$user];
            }

            $users = array_unique($users);

            if (!$includeOwnForTeam) {
                // remove the active user from the list
                $index = array_search($this->getUser(), $users);
                if ($index !== false) {
                    unset($users[$index]);
                }
            }
        } else {
            $users = [$this->getUser()];
        }

        $users = array_reduce($users, function ($current, $user) {
            $includeSuperAdmin = $this->settingsTool->getConfiguration(ConfigEnum::APPROVAL_INCLUDE_ADMIN_NY) == '1';
            if ($user->isEnabled() && (!$user->isSuperAdmin() || $includeSuperAdmin)) {
                $current[] = $user;
            }

            return $current;
        }, []);

        if (!empty($users)) {
            usort(
                $users,
                function (User $userA, User $userB) {
                    return strcmp(strtoupper($userA->getUsername()), strtoupper($userB->getUsername()));
                }
            );
        }

        return $users;
    }

    private function parseToHistoryView($userId, $startWeek): array
    {
        /** @var Approval[] $approvals */
        $approvals = $this->approvalRepository->findHistoryForUserAndWeek($userId, $startWeek);
        $approveArray = [];
        foreach ($approvals as $approval) {
            foreach ($approval->getHistory() as $history) {
                $approveArray[] = [
                    'username' => $history->getUser(),
                    'status' => $history->getStatus()->getName(),
                    'date' => $history->getDate(),
                    'message' => $history->getMessage()
                ];
            }
        }

        return $approveArray;
    }

    private function getTimesheets(?User $selectedUser, DateTime $start, DateTime $end): array
    {
        $timesheetQuery = new TimesheetQuery();
        $timesheetQuery->setUser($selectedUser);
        $dateRange = new DateRange();
        $dateRange->setBegin($start);
        $dateRange->setEnd($end);
        $timesheetQuery->setDateRange($dateRange);
        $timesheetQuery->setOrderBy('date');
        $timesheetQuery->setOrderBy('begin');
        $timesheetQuery->setOrder(BaseQuery::ORDER_ASC);

        $timesheets = $this->timesheetRepository->getTimesheetsForQuery($timesheetQuery);

        if ($this->settingsTool->isBreakChecksActive()) {
            $errors = $this->breakTimeCheckToolGER->checkBreakTime($timesheets);
        } else {
            $errors = [];
        }

        return [
            array_reduce(
                $timesheets,
                function ($result, Timesheet $timesheet) use ($errors) {
                    $date = $timesheet->getBegin()->format('Y-m-d');
                    if ($timesheet->getEnd()) {
                        $result[] = [
                            'date' => $date,
                            'begin' => $timesheet->getBegin()->format('H:i'),
                            'end' => $timesheet->getEnd()->format('H:i'),
                            'error' => \array_key_exists($date, $errors) ? $errors[$date] : [],
                            'duration' => $timesheet->getDuration(),
                            'customerName' => $timesheet->getProject()->getCustomer()->getName(),
                            'projectName' => $timesheet->getProject()->getName(),
                            'activityName' => $timesheet->getActivity()->getName(),
                            'description' => $timesheet->getDescription()
                        ];
                    }

                    return $result;
                },
                []
            ),
            $errors
        ];
    }

    private function collectCustomerForFreeDays($data)
    {
        if ($data[FormEnum::CUSTOMER_FOR_FREE_DAYS]) {
            /** @var Customer $customer */
            $customer = $data[FormEnum::CUSTOMER_FOR_FREE_DAYS];

            return $customer->getId();
        }

        return '';
    }
}
