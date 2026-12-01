<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use App\Models\WeeklyBookkeeping;
use App\Models\WeeklyBookkeepingTarget;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WeeklyBookkeepingController extends Controller
{
    public function index(Request $request): View
    {
        $user = auth()->user();
        $seesAll = $user->isAdmin() || $user->isSupervisor();

        $q = trim((string) $request->get('q'));
        $weekStart = $request->get('week_start');
        $staffFilter = (int) $request->get('staff');
        $view = (string) $request->get('view', 'week');
        $taskType = $request->get('task_type');

        // Week selection defaults to the most recent planned week so the screen
        // opens on real data rather than an empty current week.
        if ($weekStart === null || $weekStart === '') {
            $weekStart = WeeklyBookkeeping::query()
                ->visibleTo($user)
                ->orderByDesc('week_start')
                ->value('week_start');
            $weekStart = $weekStart ? Carbon::parse($weekStart)->format('Y-m-d') : now()->startOfWeek()->format('Y-m-d');
        }

        $query = WeeklyBookkeeping::query()
            ->visibleTo($user)
            ->with(['targets.client', 'targets.assignedStaff', 'targets.performedBy'])
            ->when($weekStart, fn ($query) => $query->whereDate('week_start', $weekStart))
            ->when($staffFilter, fn ($query) => $query->whereHas(
                'targets',
                fn ($t) => $t->where('assigned_staff_id', $staffFilter)
            ))
            ->when($taskType, fn ($query) => $query->whereHas('targets', fn ($t) => $t->where('task_type', $taskType)))
            ->when($q !== '', fn ($query) => $query->whereHas('targets.client', function ($query) use ($q) {
                $query->where('name', 'like', "%{$q}%")
                    ->orWhere('business_name', 'like', "%{$q}%");
            }));

        $plans = $query->orderByDesc('week_start')->orderByDesc('id')->paginate(50)->withQueryString();

        $owners = $this->assignableStaff();

        $weeks = WeeklyBookkeeping::query()
            ->visibleTo($user)
            ->select('week_start')
            ->distinct()
            ->orderByDesc('week_start')
            ->limit(30)
            ->pluck('week_start');

        // ---- Weekly grid: one row per target, laid out like the workbook ----
        $allTargets = WeeklyBookkeepingTarget::query()
            ->whereIn('weekly_bookkeeping_id', $query->pluck('id'))
            ->with(['weeklyBookkeeping'])
            ->get();

        /* client / assignedStaff / performedBy all point at `users`, so load
           them together in one query instead of three overlapping ones. */
        WeeklyBookkeepingTarget::primeUserRelations($allTargets);

        /* Resolve every payment target's "already paid in Billing" answer in a
           single query. Without this, isUnpaid()/isPaidViaBilling() below each
           ran their own Billing query for every payment target on the page. */
        WeeklyBookkeepingTarget::primePaidBillings($allTargets);

        if (! $seesAll) {
            $allTargets = $allTargets->filter(fn ($t) => $t->isAssignedTo($user) || $t->performed_by_id === $user->id);
        }

        if ($staffFilter) {
            $allTargets = $allTargets->where('assigned_staff_id', $staffFilter);
        }
        if ($taskType !== null && $taskType !== '') {
            $allTargets = $allTargets->where('task_type', $taskType);
        }
        if ($q !== '') {
            $needle = mb_strtolower($q);
            $allTargets = $allTargets->filter(
                fn ($t) => str_contains(mb_strtolower($t->displayClientName()), $needle)
            );
        }

        // Section filters mirror the workbook's Uncollected / Unfinished and
        // Unpaid columns, plus the tracker's "Attention" bucket.
        if ($view === 'unfinished') {
            $allTargets = $allTargets->filter(fn ($t) => $t->isUnfinished() || $t->isPastDue());
        } elseif ($view === 'unpaid') {
            $allTargets = $allTargets->filter(fn ($t) => $t->isUnpaid());
        } elseif ($view === 'attention') {
            $allTargets = $allTargets->filter(fn ($t) => $this->needsAttention($t));
        } elseif ($view === 'pending') {
            $allTargets = $allTargets->filter(fn ($t) => $t->isPending() || $t->isInProgress());
        } elseif ($view === 'completed') {
            $allTargets = $allTargets->filter(fn ($t) => $t->isCompleted());
        }

        /* Display order matches the workbook: day first, then task type in its
           canonical sequence (Pick-Up, Record, Return / Collect, Billing /
           Payment), then the clients within that task type. TASK_TYPES already
           declares that order, so its key position is used as the priority rank
           — never alphabetical. Clients keep their existing display-name order
           inside each task type; same-task rows therefore always stay
           consecutive. Presentation only: no records are reordered or stored. */
        $taskTypePriority = array_flip(array_keys(WeeklyBookkeeping::TASK_TYPES));

        $rows = $this->buildGridRows($allTargets->sortBy(
            fn ($t) => [
                $t->target_date?->format('Y-m-d') ?? '9999',
                $taskTypePriority[$t->task_type] ?? 99,
                $t->displayClientName(),
            ]
        )->values());

        // Side columns from the workbook: work not finished, and billing not paid.
        $unfinishedRows = $rows->filter(fn ($row) => $row['target']->isUnfinished() || $row['target']->isPastDue())->values();
        $unpaidRows = $rows->filter(fn ($row) => $row['target']->isUnpaid())->values();

        $stats = [
            'clients' => $allTargets->pluck('client_id')->unique()->count(),
            'targets' => $allTargets->count(),
            'completed' => $allTargets->filter(fn ($t) => $t->isCompleted())->count(),
            'onTime' => $allTargets->filter(fn ($t) => $t->isOnTime())->count(),
            'late' => $allTargets->filter(fn ($t) => $t->isLate())->count(),
            'pending' => $allTargets->filter(fn ($t) => $t->isPending() || $t->isInProgress())->count(),
            'unfinished' => $allTargets->filter(fn ($t) => $t->isUnfinished() || $t->isPastDue())->count(),
            'unpaid' => $allTargets->filter(fn ($t) => $t->isUnpaid())->count(),
            'byTask' => collect(WeeklyBookkeeping::TASK_TYPES)
                ->map(fn ($label, $key) => $allTargets->where('task_type', $key)->count())
                ->all(),
        ];

        /* ---- Presentation layer for the weekly operations dashboard.
           Everything below is derived from data already loaded above, so the
           redesign adds no queries and changes no stored status. */
        $weekStartCarbon = Carbon::parse($weekStart)->startOfWeek();
        $weekEndCarbon = $weekStartCarbon->copy()->endOfWeek();
        $today = now();

        $attentionTargets = $allTargets->filter(fn ($t) => $this->needsAttention($t))->values();

        // "Today's priorities" = work that needs a decision now: anything
        // already flagged, anything underway, and anything due on/before today.
        $todayTargets = $allTargets
            ->filter(function (WeeklyBookkeepingTarget $t) use ($today) {
                if ($t->isCompleted()) {
                    return false;
                }

                if ($this->needsAttention($t) || $t->isInProgress()) {
                    return true;
                }

                return $t->target_date !== null
                    && $t->target_date->startOfDay()->lte($today->copy()->startOfDay());
            })
            ->sortBy(fn ($t) => [$this->attentionRank($t), $t->target_date?->format('Y-m-d') ?? '9999', $t->displayClientName()])
            ->values();

        $todayItems = $todayTargets
            ->map(fn (WeeklyBookkeepingTarget $t) => $this->presentTarget($t, $user, $seesAll))
            ->values();

        $clientGroups = $allTargets
            ->groupBy('client_id')
            ->map(fn ($group) => $this->buildClientGroup($group, $user, $seesAll))
            ->sortBy(fn ($group) => [
                $group['attention'] > 0 ? 0 : ($group['open'] > 0 ? 1 : 2),
                $group['name'],
            ])
            ->values();

        // Per task type: how many are done vs still open, for the progress bars.
        $typeProgress = collect(WeeklyBookkeeping::TASK_TYPES)
            ->map(function ($label, $key) use ($allTargets) {
                $group = $allTargets->where('task_type', $key);
                $completed = $group->filter(fn ($t) => $t->isCompleted())->count();
                $total = $group->count();
                $attention = $group->filter(fn ($t) => $this->needsAttention($t))->count();

                return [
                    'key' => $key,
                    'label' => $label,
                    'total' => $total,
                    'completed' => $completed,
                    'attention' => $attention,
                    'percent' => $total > 0 ? (int) round(($completed / $total) * 100) : 0,
                ];
            })
            ->values();

        return view('admin.weekly-bookkeeping.index', [
            'plans' => $plans,
            'owners' => $owners,
            'weeks' => $weeks,
            'q' => $q,
            'activeWeekStart' => $weekStart,
            'activeStaff' => $staffFilter ?: null,
            'activeTaskType' => $taskType,
            'activeView' => $view,
            'taskTypes' => WeeklyBookkeeping::TASK_TYPES,
            'rows' => $rows,
            'unfinishedRows' => $unfinishedRows,
            'unpaidRows' => $unpaidRows,
            'stats' => $stats,
            'seesAll' => $seesAll,
            'weekStartCarbon' => $weekStartCarbon,
            'weekEndCarbon' => $weekEndCarbon,
            'prevWeekStart' => $weekStartCarbon->copy()->subWeek()->format('Y-m-d'),
            'nextWeekStart' => $weekStartCarbon->copy()->addWeek()->format('Y-m-d'),
            'currentWeekStart' => $today->copy()->startOfWeek()->format('Y-m-d'),
            'isCurrentWeek' => $weekStartCarbon->isSameWeek($today),
            'hasActiveFilters' => $q !== '' || $staffFilter > 0 || ($taskType !== null && $taskType !== '') || $view !== 'week',
            'summary' => [
                'clients' => $stats['clients'],
                'tasks' => $stats['targets'],
                'completed' => $stats['completed'],
                'pending' => $allTargets->filter(fn ($t) => $t->isPending() || $t->isInProgress())->count(),
                'attention' => $attentionTargets->count(),
            ],
            'attentionTargets' => $attentionTargets,
            'todayTargets' => $todayTargets,
            'todayItems' => $todayItems,
            'clientGroups' => $clientGroups,
            'typeProgress' => $typeProgress,
            'canCopyPrevious' => $this->canCopyPreviousWeek($user, $weekStartCarbon),
        ]);
    }

    /**
     * Whether the "Copy last week's assignments" action applies to this week:
     * the viewer may set targets, the week has none yet, and an earlier week has some.
     */
    private function canCopyPreviousWeek(User $user, Carbon $weekStart): bool
    {
        if (! $user->isOperational()) {
            return false;
        }

        $date = $weekStart->copy()->startOfWeek()->format('Y-m-d');

        $hasTargets = WeeklyBookkeeping::query()
            ->whereDate('week_start', $date)
            ->whereHas('targets')
            ->exists();

        return ! $hasTargets
            && WeeklyBookkeeping::query()
                ->whereDate('week_start', '<', $date)
                ->whereHas('targets')
                ->exists();
    }

    /**
     * Whether a task still needs a person to act on it.
     *
     * Composed only from facts the model already tracks: nobody is named on the
     * task, the week has closed with the task unfinished, or billing is still
     * outstanding. Nothing new is persisted and no existing status rule moves.
     */
    private function needsAttention(WeeklyBookkeepingTarget $target): bool
    {
        if ($target->isCompleted()) {
            return false;
        }

        return $target->assigned_staff_id === null
            || $target->isPastDue()
            || $target->isUnpaid();
    }

    /** Sort key so flagged work always leads the list. */
    private function attentionRank(WeeklyBookkeepingTarget $target): int
    {
        if ($this->needsAttention($target)) {
            return 0;
        }

        return $target->isInProgress() ? 1 : 2;
    }

    /**
     * One client's tasks, shaped for the client-centric task list. Each entry
     * carries the action flags the view needs so the template does not have to
     * re-derive permissions or status.
     *
     * @param  \Illuminate\Support\Collection<int, WeeklyBookkeepingTarget>  $group
     * @return array<string, mixed>
     */
    private function buildClientGroup($group, User $user, bool $seesAll): array
    {
        $group = $group->sortBy(fn (WeeklyBookkeepingTarget $t) => [
            $this->attentionRank($t),
            $t->target_date?->format('Y-m-d') ?? '9999',
            $t->taskLabel(),
        ])->values();

        $items = $group
            ->map(fn (WeeklyBookkeepingTarget $t) => $this->presentTarget($t, $user, $seesAll))
            ->values();

        return [
            'client_id' => $group->first()?->client_id,
            'name' => $group->first()?->displayClientName() ?? 'Client',
            'items' => $items,
            'total' => $items->count(),
            'completed' => $items->where('status', 'completed')->count(),
            'attention' => $items->where('status', 'attention')->count(),
            'open' => $items->where('status', '!=', 'completed')->count(),
        ];
    }

    /**
     * Flatten a target into exactly what the dashboard renders, including which
     * inline actions the viewer is allowed to run. Mirrors the controller's
     * authorizeManageTarget() rules so a hidden button is never a 403 waiting to
     * happen.
     *
     * @return array<string, mixed>
     */
    private function presentTarget(WeeklyBookkeepingTarget $t, User $user, bool $seesAll): array
    {
        $canManage = $seesAll || $t->isAssignedTo($user);
        $needsAttention = $this->needsAttention($t);

        $status = match (true) {
            $needsAttention => 'attention',
            $t->isCompleted() => 'completed',
            $t->isInProgress() => 'in_progress',
            default => 'pending',
        };

        return [
            'id' => $t->id,
            'bookkeeping_id' => $t->weekly_bookkeeping_id,
            'client_name' => $t->displayClientName(),
            'task_type' => $t->task_type,
            'task_label' => $t->taskLabel(),
            'status' => $status,
            'status_label' => match ($status) {
                'completed' => $t->isLate() ? 'Completed Late' : 'Completed',
                'in_progress' => 'In Progress',
                'attention' => 'Attention',
                default => 'Pending',
            },
            'target_date' => $t->target_date,
            'due_label' => $this->dueLabel($t),
            'is_overdue' => $needsAttention && $t->target_date !== null && $t->target_date->isPast(),
            'staff_name' => $t->assignedStaffDisplayName(),
            'cell_label' => $t->cellLabel(),
            'timing_label' => $t->timingLabel(),
            'show_url' => route('admin.weekly-bookkeeping.show', $t->weekly_bookkeeping_id).'#target-'.$t->id,
            'can_start' => $canManage && $t->isPending(),
            'can_manage' => $canManage,
            'can_reassign' => $seesAll,
            'needs_attention' => $needsAttention,
            'has_attachment' => $t->hasAttachment(),
            /* Compact extras for the tracker row: an outstanding balance and
               whether a remark was left, so neither needs a new column. */
            'balance_summary' => $t->balanceSummary(),
            'balance_note' => $t->balance_note,
            'has_remarks' => filled($t->notes),
        ];
    }

    /** Plain-language due text, relative to today, for the task list. */
    private function dueLabel(WeeklyBookkeepingTarget $target): string
    {
        if ($target->target_date === null) {
            return 'No date';
        }

        $days = (int) now()->startOfDay()->diffInDays($target->target_date->copy()->startOfDay(), false);

        return match (true) {
            $days === 0 => 'Due today',
            $days === 1 => 'Due tomorrow',
            $days === -1 => '1 day overdue',
            $days < 0 => abs($days).' days overdue',
            $days <= 6 => 'Due '.now()->copy()->startOfDay()->addDays($days)->format('D'),
            default => 'Due '.$target->target_date->format('M j'),
        };
    }

    /**
     * Printable/portable copy of the comparison sheet. It reuses the same
     * visibility rules as the tracker so a staff member can never export work
     * that was not assigned to them.
     */
    public function report(Request $request): View
    {
        $user = auth()->user();
        $seesAll = $user->isAdmin() || $user->isSupervisor();

        $weekStart = (string) $request->get('week_start');
        $weekStart = $weekStart !== ''
            ? Carbon::parse($weekStart)->startOfWeek()
            : WeeklyBookkeeping::query()
                ->visibleTo($user)
                ->orderByDesc('week_start')
                ->value('week_start');

        $weekStart = $weekStart
            ? Carbon::parse($weekStart)->startOfWeek()
            : now()->startOfWeek();

        $plans = WeeklyBookkeeping::query()
            ->visibleTo($user)
            ->whereDate('week_start', $weekStart->format('Y-m-d'))
            ->with('staff')
            ->orderByDesc('id')
            ->get();

        $targets = WeeklyBookkeepingTarget::query()
            ->whereIn('weekly_bookkeeping_id', $plans->pluck('id'))
            ->with(['client', 'assignedStaff', 'performedBy'])
            ->get();

        if (! $seesAll) {
            $targets = $targets->filter(
                fn ($t) => $t->isAssignedTo($user) || $t->performed_by_id === $user->id
            );
        }

        $rows = $this->buildGridRows($targets->sortBy(
            fn ($t) => [$t->target_date?->format('Y-m-d') ?? '9999', $t->displayClientName(), $t->task_type]
        )->values());

        return view('admin.weekly-bookkeeping.report', [
            'plans' => $plans,
            'weekStart' => $weekStart,
            'weekEnd' => $weekStart->copy()->endOfWeek(),
            'rows' => $rows,
            'unfinishedRows' => $rows->filter(fn ($row) => $row['target']->isUnfinished() || $row['target']->isPastDue())->values(),
            'unpaidRows' => $rows->filter(fn ($row) => $row['target']->isUnpaid())->values(),
            'stats' => [
                'clients' => $targets->pluck('client_id')->unique()->count(),
                'targets' => $targets->count(),
                'completed' => $targets->filter(fn ($t) => $t->isCompleted())->count(),
                'onTime' => $targets->filter(fn ($t) => $t->isOnTime())->count(),
                'late' => $targets->filter(fn ($t) => $t->isLate())->count(),
                'pending' => $targets->filter(fn ($t) => $t->isPending() || $t->isInProgress())->count(),
            ],
        ]);
    }

    /**
     * Mirrors the comparison sheet: each target becomes one row, and only the
     * column matching its task type carries a value. The remaining columns
     * render as the workbook's "-", so the grid stays scannable.
     */
    private function buildGridRows($targets): \Illuminate\Support\Collection
    {
        return $targets->map(function (WeeklyBookkeepingTarget $target) {
            $cells = [];
            foreach (array_keys(WeeklyBookkeeping::TASK_TYPES) as $type) {
                $cells[$type] = $type === $target->task_type ? $target : null;
            }

            return [
                'target' => $target,
                'cells' => $cells,
            ];
        });
    }

    public function create(Request $request): View
    {
        $user = auth()->user();
        abort_unless($user !== null && $user->isOperational(), 403, 'Only operational accounts can set weekly targets.');

        $weekStart = (string) $request->get('week_start');
        $weekStartCarbon = $weekStart !== ''
            ? Carbon::parse($weekStart)->startOfWeek()
            : now()->startOfWeek();
        $weekEnd = $weekStartCarbon->copy()->endOfWeek();

        $plan = WeeklyBookkeeping::query()
            ->whereDate('week_start', $weekStartCarbon->format('Y-m-d'))
            ->first();

        if ($plan) {
            $this->authorizePlanManagement($plan);
        }

        /* Load every relation the form reads in one go. Without this, each
           target ran its own staff and week lookup, which is an N+1 that times
           out on a slow database connection. */
        $existing = $plan
            ? $plan->targets()->with(['client', 'assignedStaff'])->get()
            : collect();

        if ($plan) {
            // The parent week is already in memory, so reuse it instead of
            // letting each target query it again.
            $existing->each(fn ($t) => $t->setRelation('weeklyBookkeeping', $plan));
        }

        $existingByClient = $existing->groupBy('client_id')
            ->map(fn ($targets) => $targets->groupBy('task_type'));

        $weeks = [];
        for ($i = 0; $i < 12; $i++) {
            $date = now()->copy()->startOfWeek()->addWeeks($i);
            $weeks[$date->format('Y-m-d')] = $date->format('M j, Y') . ' – ' . $date->copy()->endOfWeek()->format('M j, Y');
        }

        $clients = User::query()
            ->where('role', User::ROLE_CLIENT)
            ->orderBy('name')
            ->get(['id', 'name', 'business_name', 'profile_image_path']);

        return view('admin.weekly-bookkeeping.create', [
            'weeks' => $weeks,
            'activeWeekStart' => $weekStartCarbon->format('Y-m-d'),
            'activeWeekEnd' => $weekEnd->format('Y-m-d'),
            'clients' => $clients,
            'existingByClient' => $existingByClient,
            'plan' => $plan,
            'taskTypes' => WeeklyBookkeeping::TASK_TYPES,
            'upcomingWeeks' => $weeks,
            'assignableStaff' => $this->assignableStaff(),
        ]);
    }

    /**
     * Draft assignments for an empty week, derived from the most recent earlier
     * week that has targets. Returned as unsaved form rows; nothing is written.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function previousWeekDraftAssignments(Carbon $weekStart, Carbon $weekEnd, User $user): \Illuminate\Support\Collection
    {
        $previousPlan = WeeklyBookkeeping::query()
            ->visibleTo($user)
            ->whereDate('week_start', '<', $weekStart->format('Y-m-d'))
            ->whereHas('targets')
            ->with(['targets.assignedStaff', 'targets.client'])
            ->orderByDesc('week_start')
            ->first();

        if (! $previousPlan) {
            return collect();
        }

        $previousWeekStart = Carbon::parse($previousPlan->week_start)->startOfWeek();
        $dayShift = (int) $previousWeekStart->diffInDays($weekStart, false);

        $assignable = $this->assignableStaff()->keyBy('id');
        $validClientIds = User::query()
            ->where('role', User::ROLE_CLIENT)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        return $previousPlan->targets
            ->filter(function (WeeklyBookkeepingTarget $target) use ($assignable, $validClientIds) {
                return $target->client_id
                    && $validClientIds->has((int) $target->client_id)
                    && in_array($target->task_type, array_keys(WeeklyBookkeeping::TASK_TYPES), true)
                    && $target->assigned_staff_id
                    && $assignable->has((int) $target->assigned_staff_id);
            })
            ->sortBy(fn (WeeklyBookkeepingTarget $t) => [
                $t->target_date?->format('Y-m-d') ?? '9999',
                array_search($t->task_type, array_keys(WeeklyBookkeeping::TASK_TYPES), true),
                $t->displayClientName(),
            ])
            ->values()
            ->map(function (WeeklyBookkeepingTarget $source) use ($dayShift, $weekStart, $weekEnd, $assignable) {
                $date = $source->target_date
                    ? Carbon::parse($source->target_date)->startOfDay()->addDays($dayShift)
                    : null;

                if ($date && ($date->lt($weekStart->copy()->startOfDay()) || $date->gt($weekEnd->copy()->startOfDay()))) {
                    $date = $weekStart->copy()->startOfDay();
                }

                $staffId = (int) $source->assigned_staff_id;

                return [
                    'client_id' => (int) $source->client_id,
                    'client_name' => $source->displayClientName(),
                    'task_type' => $source->task_type,
                    'assigned_staff_id' => $staffId,
                    'assigned_staff_name' => $assignable[$staffId]->name,
                    'target_date' => $date?->format('Y-m-d'),
                ];
            })
            ->values();
    }

    /**
     * Copies the most recent earlier week's assignments into the selected week.
     *
     * Only runs for a week that has no targets yet, so it can never overwrite or
     * duplicate existing work. Each target keeps its client, task type and staff
     * member, its target date moves forward by the same number of days as the
     * week, and it starts fresh as Pending: status, notes, evidence and payment
     * details are not carried over.
     */
    public function copyPreviousWeek(Request $request): RedirectResponse
    {
        $user = auth()->user();
        abort_unless($user !== null && $user->isOperational(), 403, 'Only operational accounts can set weekly targets.');

        $validated = $request->validate(['week_start' => ['required', 'date']]);

        $weekStart = Carbon::parse($validated['week_start'])->startOfWeek();
        $weekEnd = $weekStart->copy()->endOfWeek();
        $weekStartDate = $weekStart->format('Y-m-d');
        $weekEndDate = $weekEnd->format('Y-m-d');
        $back = redirect()->route('admin.weekly-bookkeeping.index', ['week_start' => $weekStartDate]);
        $alreadyHasTargets = 'This week already has targets, so nothing was copied.';

        try {
            $result = DB::transaction(function () use ($user, $weekStart, $weekEnd, $weekStartDate, $weekEndDate, $alreadyHasTargets) {
                $plan = WeeklyBookkeeping::query()
                    ->whereDate('week_start', $weekStartDate)
                    ->lockForUpdate()
                    ->first();

                if ($plan) {
                    $this->authorizePlanManagement($plan);

                    if ($plan->targets()->exists()) {
                        return ['status' => $alreadyHasTargets];
                    }
                }

                $previousPlan = $this->findPreviousCopySourcePlan($user, $weekStartDate);
                if (! $previousPlan) {
                    return ['error' => 'There is no earlier week with assignments to copy.'];
                }

                if ($plan === null) {
                    $plan = WeeklyBookkeeping::query()->create([
                        'staff_id' => $user->id,
                        'week_start' => $weekStartDate,
                        'week_end' => $weekEndDate,
                        'status' => WeeklyBookkeeping::STATUS_NOT_STARTED,
                    ]);
                }

                if ($plan->targets()->exists()) {
                    return ['status' => $alreadyHasTargets];
                }

                return $this->copyPreviousWeekTargetsIntoPlan($plan, $previousPlan, $weekStart, $weekEnd, $weekStartDate, $weekEndDate, $user);
            });
        } catch (QueryException $e) {
            if (! $this->isWeeklyBookkeepingWeekStartUniqueViolation($e)) {
                throw $e;
            }

            $result = $this->recoverCopyPreviousWeekAfterUniqueRace($user, $weekStart, $weekEnd, $weekStartDate, $weekEndDate, $alreadyHasTargets);
        }

        if (isset($result['error'])) {
            return $back->withErrors(['action' => $result['error']]);
        }

        if (isset($result['copied'])) {
            return $back->with('status', sprintf(
                'Copied %d task%s from the week of %s. Review them, then adjust as needed.',
                $result['copied'],
                $result['copied'] === 1 ? '' : 's',
                $result['previous_week']
            ));
        }

        return $back->with('status', $result['status'] ?? $alreadyHasTargets);
    }

    /**
     * @return array{copied:int,previous_week:string}|array{status:string}|array{error:string}
     */
    private function recoverCopyPreviousWeekAfterUniqueRace(User $user, Carbon $weekStart, Carbon $weekEnd, string $weekStartDate, string $weekEndDate, string $alreadyHasTargets): array
    {
        return DB::transaction(function () use ($user, $weekStart, $weekEnd, $weekStartDate, $weekEndDate, $alreadyHasTargets) {
            $winningPlan = WeeklyBookkeeping::query()
                ->whereDate('week_start', $weekStartDate)
                ->lockForUpdate()
                ->first();

            if (! $winningPlan) {
                return ['status' => $alreadyHasTargets];
            }

            $this->authorizePlanManagement($winningPlan);

            if ($winningPlan->targets()->exists()) {
                return ['status' => $alreadyHasTargets];
            }

            $previousPlan = $this->findPreviousCopySourcePlan($user, $weekStartDate);
            if (! $previousPlan) {
                return ['error' => 'There is no earlier week with assignments to copy.'];
            }

            if ($winningPlan->targets()->exists()) {
                return ['status' => $alreadyHasTargets];
            }

            return $this->copyPreviousWeekTargetsIntoPlan($winningPlan, $previousPlan, $weekStart, $weekEnd, $weekStartDate, $weekEndDate, $user);
        });
    }

    private function findPreviousCopySourcePlan(User $user, string $weekStartDate): ?WeeklyBookkeeping
    {
        return WeeklyBookkeeping::query()
            ->visibleTo($user)
            ->whereDate('week_start', '<', $weekStartDate)
            ->whereHas('targets')
            ->with('targets')
            ->orderByDesc('week_start')
            ->first();
    }

    /**
     * @return array{copied:int,previous_week:string}
     */
    private function copyPreviousWeekTargetsIntoPlan(WeeklyBookkeeping $targetPlan, WeeklyBookkeeping $previousPlan, Carbon $weekStart, Carbon $weekEnd, string $weekStartDate, string $weekEndDate, User $user): array
    {
        $dayShift = (int) Carbon::parse($previousPlan->week_start)->startOfWeek()->diffInDays($weekStart, false);
        $count = 0;

        foreach ($previousPlan->targets as $source) {
            $date = $source->target_date
                ? Carbon::parse($source->target_date)->addDays($dayShift)->startOfDay()
                : null;

            if ($date && ($date->lt($weekStart->copy()->startOfDay()) || $date->gt($weekEnd->copy()->startOfDay()))) {
                $date = $weekStart->copy()->startOfDay();
            }

            $targetPlan->targets()->create([
                'client_id' => $source->client_id,
                'task_type' => $source->task_type,
                'target_date' => $date?->format('Y-m-d'),
                'assigned_staff_id' => $source->assigned_staff_id,
                'assigned_staff_name' => $source->assigned_staff_name,
                'actual_status' => WeeklyBookkeepingTarget::ACTUAL_STATUS_PENDING,
            ]);

            $count++;
        }

        $targetPlan->syncOverallStatus();

        ActivityLog::record(
            $user,
            'weekly_bookkeeping.targets_saved',
            sprintf(
                'Weekly target for %s - %s copied from the week of %s (%d task%s).',
                Carbon::parse($weekStartDate)->format('M j, Y'),
                Carbon::parse($weekEndDate)->format('M j, Y'),
                Carbon::parse($previousPlan->week_start)->format('M j, Y'),
                $count,
                $count === 1 ? '' : 's'
            ),
            instance: null,
            bookkeeping: $targetPlan
        );

        return [
            'copied' => $count,
            'previous_week' => Carbon::parse($previousPlan->week_start)->format('M j, Y'),
        ];
    }
    /**
     * Accounts allowed to own an individual task. Mirrors the workbook, where
     * every task names the staff member responsible for it.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function assignableStaff(): \Illuminate\Support\Collection
    {
        return User::query()
            ->whereIn('role', [User::ROLE_STAFF, User::ROLE_SUPERVISOR, User::ROLE_ADMIN])
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'role']);
    }

    private function assignableClients(): \Illuminate\Support\Collection
    {
        return User::query()
            ->where('role', User::ROLE_CLIENT)
            ->orderBy('name')
            ->get(['id', 'name', 'business_name']);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = auth()->user();
        abort_unless($user !== null && $user->isOperational(), 403, 'Only operational accounts can set weekly targets.');

        $validated = $request->validate([
            'week_start' => ['required', 'date'],
            'clients' => ['required', 'array', 'min:1'],
            'clients.*' => ['required', 'integer', 'exists:users,id'],
            'tasks' => ['nullable', 'array'],
            'tasks.*' => ['array'],
            'tasks.*.*' => ['required', 'in:pickup,record,return,payment'],
            /* Either one date for the whole client, which is how the planner has
               always submitted it, or a per-task map so two staff members on the
               same client can hold different dates. resolveAssignmentDate()
               range-checks whichever shape arrived against the plan's week. */
            'target_date' => ['nullable', 'array'],
            'target_date.*' => ['nullable'],
            'assignee' => ['nullable', 'array'],
            'assignee.*' => ['array'],
            'assignee.*.*' => ['nullable', 'integer', 'exists:users,id'],
            'selected_date' => ['nullable', 'date'],
            'priority' => ['nullable', 'string', 'in:low,medium,high'],
        ]);

        $weekStart = Carbon::parse($validated['week_start'])->startOfWeek();
        $weekEnd = $weekStart->copy()->endOfWeek();

        $selectedClientIds = array_values(array_map('intval', $validated['clients']));
        $tasks = $request->input('tasks', []);
        $dates = $request->input('target_date', []);
        $assigneeInput = $request->input('assignee', []);

        /* Reject the whole submission before anything is written when a selected
           client is incomplete. Client-side checks can be bypassed, so every
           client × task the request claims to schedule is validated here: the
           account must be a client, it must carry at least one task, and every
           task must name a staff member who is allowed to own it. One bad row
           fails the entire request rather than saving the valid portion. */
        $this->assertSelectionIsComplete($selectedClientIds, $tasks, $assigneeInput);

        /* Resolve and range-check every date up front. The plan row is created
           below, and a rejected date must not leave a half-built week behind. */
        $resolvedDates = [];

        foreach ($selectedClientIds as $clientId) {
            foreach ($tasks[$clientId] ?? [] as $taskType) {
                /* Resolved per task, so one client can carry a different date for
                   each task type when the planner submits a per-task map. */
                $resolvedDates[$clientId][$taskType] = $this->resolveAssignmentDate(
                    $dates[$clientId] ?? null,
                    $taskType,
                    $weekStart,
                    $weekEnd,
                    $clientId
                );
            }
        }

        /* Every write for this submission — the plan row, each target upsert,
           the removals and the overall status — happens inside one transaction
           so a failure halfway through cannot leave a partially saved week. */
        $result = DB::transaction(function () use (
            $weekStart,
            $weekEnd,
            $user,
            $selectedClientIds,
            $tasks,
            $assigneeInput,
            $resolvedDates
        ) {
            $plan = WeeklyBookkeeping::query()
                ->whereDate('week_start', $weekStart->format('Y-m-d'))
                ->lockForUpdate()
                ->first();

            if ($plan) {
                $this->authorizePlanManagement($plan);
            }

            $wasNew = $plan === null;
            if ($plan === null) {
                $plan = WeeklyBookkeeping::query()->create([
                    'staff_id' => $user->id,
                    'week_start' => $weekStart->format('Y-m-d'),
                    'week_end' => $weekEnd->format('Y-m-d'),
                    'status' => WeeklyBookkeeping::STATUS_NOT_STARTED,
                ]);
            } else {
                $plan->update(['week_end' => $weekEnd->format('Y-m-d')]);
            }

            // Only operational accounts may own a task; a Record-only bookkeeper
            // and a Pick-Up/Return/Payment bookkeeper are both valid assignees.
            $assignableIds = $this->assignableStaff()->pluck('id')->map('intval')->all();
            $assignableNames = $this->assignableStaff()->pluck('name', 'id');

            $newTargets = 0;
            $updatedTargets = 0;
            $reassigned = 0;
            $keepKeys = [];

            foreach ($selectedClientIds as $clientId) {
                $clientTasks = $tasks[$clientId] ?? [];

                foreach ($clientTasks as $taskType) {
                    $date = $resolvedDates[$clientId][$taskType] ?? null;

                    $keepKeys[] = $clientId.':'.$taskType;

                    $rawAssignee = $assigneeInput[$clientId][$taskType] ?? null;
                    $assigneeId = ($rawAssignee !== null && $rawAssignee !== '' && in_array((int) $rawAssignee, $assignableIds, true))
                        ? (int) $rawAssignee
                        : null;

                    $target = $plan->targets()->where('client_id', $clientId)
                        ->where('task_type', $taskType)
                        ->first();

                    if ($target) {
                        $target->target_date = $date;

                        if ($target->assigned_staff_id !== $assigneeId) {
                            $previous = $target->assignedStaffDisplayName();
                            $target->assigned_staff_id = $assigneeId;
                            $target->assigned_staff_name = $assigneeId ? $assignableNames[$assigneeId] : null;
                            $reassigned++;

                            if (! $target->isPending()) {
                                ActivityLog::record(
                                    $user,
                                    'weekly_bookkeeping.target.reassigned',
                                    sprintf(
                                        '%s for %s reassigned from %s to %s.',
                                        $target->taskLabel(),
                                        $target->displayClientName(),
                                        $previous !== '' ? $previous : 'Unassigned',
                                        $assigneeId ? $assignableNames[$assigneeId] : 'Unassigned'
                                    ),
                                    instance: null,
                                    bookkeeping: $plan
                                );
                            }
                        }

                        $target->saveQuietly();
                        $updatedTargets++;
                    } else {
                        $plan->targets()->create([
                            'client_id' => $clientId,
                            'task_type' => $taskType,
                            'target_date' => $date,
                            'assigned_staff_id' => $assigneeId,
                            'assigned_staff_name' => $assigneeId ? $assignableNames[$assigneeId] : null,
                            'actual_status' => WeeklyBookkeepingTarget::ACTUAL_STATUS_PENDING,
                        ]);
                        $newTargets++;

                        ActivityLog::record(
                            $user,
                            'weekly_bookkeeping.target_added',
                            sprintf(
                                'Target added: %s — %s (Target date: %s%s).',
                                $this->clientName($clientId),
                                WeeklyBookkeepingTarget::TASK_TYPES[$taskType] ?? $taskType,
                                $date ? Carbon::parse($date)->format('M j, Y') : 'Any day',
                                $assigneeId ? ', assigned to '.$assignableNames[$assigneeId] : ''
                            ),
                            instance: null,
                            bookkeeping: $plan
                        );
                    }
                }
            }

            $removed = 0;
            foreach ($plan->targets as $target) {
                $key = $target->client_id.':'.$target->task_type;
                if (in_array($key, $keepKeys, true)) {
                    continue;
                }

                if ($target->actual_status === WeeklyBookkeepingTarget::ACTUAL_STATUS_PENDING) {
                    $target->delete();
                    $removed++;

                    ActivityLog::record(
                        $user,
                        'weekly_bookkeeping.target_removed',
                        sprintf('Target removed: %s — %s.', $this->clientName($target->client_id), $target->taskLabel()),
                        instance: null,
                        bookkeeping: $plan
                    );
                } else {
                    ActivityLog::record(
                        $user,
                        'weekly_bookkeeping.target_removed',
                        sprintf(
                            'Target removed from weekly list: %s — %s (work already recorded, history preserved).',
                            $this->clientName($target->client_id),
                            $target->taskLabel()
                        ),
                        instance: null,
                        bookkeeping: $plan
                    );
                }
            }

            $plan->syncOverallStatus();

            return [
                'plan' => $plan,
                'wasNew' => $wasNew,
                'newTargets' => $newTargets,
                'updatedTargets' => $updatedTargets,
                'reassigned' => $reassigned,
                'removed' => $removed,
                'keepKeys' => $keepKeys,
            ];
        });

        $plan = $result['plan'];
        $wasNew = $result['wasNew'];
        $reassigned = $result['reassigned'];
        $keepKeys = $result['keepKeys'];

        $activity = sprintf(
            'Weekly target saved for %s – %s (%d client%s, %d task%s, %d reassigned).',
            $plan->week_start->format('M j, Y'),
            $plan->week_end->format('M j, Y'),
            count(array_unique($selectedClientIds)),
            count(array_unique($selectedClientIds)) === 1 ? '' : 's',
            count($keepKeys),
            count($keepKeys) === 1 ? '' : 's',
            $reassigned
        );
        if ($wasNew) {
            $activity = 'Weekly target created for week of '.$plan->week_start->format('M j, Y').'. '.sprintf(
                '%d client%s, %d task%s selected.',
                count(array_unique($selectedClientIds)),
                count(array_unique($selectedClientIds)) === 1 ? '' : 's',
                count($keepKeys),
                count($keepKeys) === 1 ? '' : 's'
            );
        }

        ActivityLog::record($user, 'weekly_bookkeeping.targets_saved', $activity, instance: null, bookkeeping: $plan);

        return redirect()->route('admin.weekly-bookkeeping.show', $plan)
            ->with('status', 'Weekly targets saved.');
    }

    /**
     * Resolves the target date for a single (client, task type) assignment.
     *
     * The submitted value is either one date for the whole client, which is how
     * the client matrix has always posted it, or a per-task map. Either way the
     * date is range-checked against the plan's own week.
     *
     * The error is keyed the way the planner addresses the field, so an invalid
     * date is reported against the client whose row it came from.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    private function resolveAssignmentDate(mixed $raw, string $taskType, Carbon $weekStart, Carbon $weekEnd, int|string $clientId): ?string
    {
        $errorKey = 'target_date.'.$clientId;

        if (is_array($raw)) {
            $errorKey .= '.'.$taskType;
            $raw = $raw[$taskType] ?? null;
        }

        if ($raw === null || $raw === '') {
            return null;
        }

        try {
            $date = Carbon::parse($raw);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                $errorKey => 'The target date is not a valid date.',
            ]);
        }

        $from = $weekStart->copy()->startOfDay();
        $to = $weekEnd->copy()->endOfDay();

        if ($date->startOfDay()->lt($from) || $date->startOfDay()->gt($to)) {
            throw ValidationException::withMessages([
                $errorKey => 'The target date must fall between '
                    .$from->format('M j, Y').' and '.$to->format('M j, Y').'.',
            ]);
        }

        return $date->format('Y-m-d');
    }

    private function computeTargetDate(?Carbon $selectedDate, ?string $priority): ?Carbon
    {
        if (! $selectedDate || ! $priority) {
            return null;
        }

        $selected = Carbon::createFromFormat('Y-m-d', $selectedDate->format('Y-m-d'))->startOfDay();
        $offset = match ($priority) {
            'low' => 0,
            'medium' => 1,
            'high' => 2,
            default => 1,
        };

        return $selected->copy()->addDays($offset)->startOfDay();
    }

    /**
     * Verifies that every client and task in a client-matrix submission is
     * complete before any of it is written.
     *
     * One invalid client, or a single task missing its staff member, throws and
     * fails the entire request: the planner never saves only the valid rows.
     * The error keys match the field names the form posts, so the messages land
     * against the offending client's row.
     *
     * @param  list<int>  $selectedClientIds
     * @param  array<int|string, array<int, string>>  $tasks
     * @param  array<int|string, array<string, mixed>>  $assigneeInput
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    private function assertSelectionIsComplete(array $selectedClientIds, array $tasks, array $assigneeInput): void
    {
        $allowedTaskTypes = array_keys(WeeklyBookkeepingTarget::TASK_TYPES);
        $assignableIds = $this->assignableStaff()->pluck('id')->map('intval')->all();

        /* Only real client accounts may carry bookkeeping work, so an id that
           resolves to a staff or admin account is rejected rather than saved. */
        $clientIds = User::query()
            ->whereIn('id', $selectedClientIds)
            ->where('role', User::ROLE_CLIENT)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        foreach ($selectedClientIds as $clientId) {
            if (! in_array($clientId, $clientIds, true)) {
                throw ValidationException::withMessages([
                    'clients' => 'One or more selected accounts are not clients.',
                ]);
            }
        }

        foreach ($selectedClientIds as $clientId) {
            $clientTasks = $tasks[$clientId] ?? [];

            if (! is_array($clientTasks) || $clientTasks === []) {
                throw ValidationException::withMessages([
                    'tasks.'.$clientId => 'Every selected client needs at least one target task.',
                ]);
            }

            foreach (array_values(array_unique($clientTasks)) as $taskType) {
                if (! is_string($taskType) || ! in_array($taskType, $allowedTaskTypes, true)) {
                    throw ValidationException::withMessages([
                        'tasks.'.$clientId => 'One or more selected tasks are not valid task types.',
                    ]);
                }

                $rawAssignee = $assigneeInput[$clientId][$taskType] ?? null;

                if ($rawAssignee === null || $rawAssignee === ''
                    || ! in_array((int) $rawAssignee, $assignableIds, true)) {
                    throw ValidationException::withMessages([
                        'assignee.'.$clientId.'.'.$taskType => 'The '
                            .(WeeklyBookkeepingTarget::TASK_TYPES[$taskType] ?? $taskType)
                            .' task for this client needs a staff member who can own it.',
                    ]);
                }
            }
        }
    }

    /**
     * Adds one staff-centered batch of weekly assignments: a single staff member,
     * one target date, one task type and any number of clients.
     *
     * This writes exactly the same row the client matrix writes — one target per
     * (client, task type) — but reached from the other direction, so naming
     * Angeli once covers three clients instead of the administrator repeating the
     * same selection for every row.
     *
     * The week is still the organising unit and the target date is still stored
     * per assignment, so two staff members inside the same week keep their own
     * independent dates.
     */
    public function bulkAssign(Request $request): RedirectResponse
    {
        $user = auth()->user();
        abort_unless($user !== null && $user->isOperational(), 403, 'Only operational accounts can set weekly targets.');

        $weekStart = Carbon::parse((string) $request->input('week_start'))->startOfWeek();
        $weekEnd = $weekStart->copy()->endOfWeek();

        $validated = $request->validate([
            'week_start' => ['required', 'date'],
            'assigned_staff_id' => ['required', 'integer', 'exists:users,id'],
            'task_type' => ['required', 'in:pickup,record,return,payment'],
            'target_date' => [
                'sometimes',
                'nullable',
                'date',
                'after_or_equal:'.$weekStart->format('Y-m-d'),
                'before_or_equal:'.$weekEnd->format('Y-m-d'),
            ],
            'selected_date' => [
                'nullable',
                'date',
                'after_or_equal:'.$weekStart->format('Y-m-d'),
                'before_or_equal:'.$weekEnd->format('Y-m-d'),
            ],
            'priority' => ['nullable', 'string', 'in:low,medium,high'],
            'client_ids' => ['required', 'array', 'min:1'],
            'client_ids.*' => ['required', 'integer', 'exists:users,id'],
        ]);

        $selectedDate = ! empty($validated['selected_date'])
            ? Carbon::parse($validated['selected_date'])->startOfDay()
            : null;

        // Only operational accounts may own a task, matching the client matrix.
        $assignee = $this->assignableStaff()->firstWhere('id', (int) $validated['assigned_staff_id']);

        if (! $assignee) {
            throw ValidationException::withMessages([
                'assigned_staff_id' => 'The selected account cannot be assigned a task.',
            ]);
        }

        $clientIds = array_values(array_unique(array_map('intval', $validated['client_ids'])));

        /* Bookkeeping work is only ever handed to a client account, so an id that
           resolves to any other role is rejected rather than silently creating a
           target against a staff member. */
        $validClientIds = User::query()
            ->whereIn('id', $clientIds)
            ->where('role', User::ROLE_CLIENT)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (count($validClientIds) !== count($clientIds)) {
            throw ValidationException::withMessages([
                'client_ids' => 'One or more selected accounts are not clients.',
            ]);
        }

        $plan = WeeklyBookkeeping::query()
            ->whereDate('week_start', $weekStart->format('Y-m-d'))
            ->lockForUpdate()
            ->first();

        if ($plan) {
            $this->authorizePlanManagement($plan);
        }

        $wasNew = $plan === null;

        if ($plan === null) {
            $plan = WeeklyBookkeeping::query()->create([
                'staff_id' => $user->id,
                'week_start' => $weekStart->format('Y-m-d'),
                'week_end' => $weekEnd->format('Y-m-d'),
                'status' => WeeklyBookkeeping::STATUS_NOT_STARTED,
            ]);
        } else {
            $plan->update(['week_end' => $weekEnd->format('Y-m-d')]);
        }

        $taskType = $validated['task_type'];
        $taskLabel = WeeklyBookkeepingTarget::TASK_TYPES[$taskType] ?? $taskType;

        /* The date the planner picked. The form posts it as `selected_date`; an
           explicit `target_date` wins if one is ever sent. Record tasks derive
           their deadline from the picked date plus the priority, and fall back to
           the picked date when no priority was chosen. Every other task type uses
           the picked date as is. */
        $explicitDate = $validated['target_date'] ?? $validated['selected_date'] ?? null;
        $explicitDate = $explicitDate ? Carbon::parse($explicitDate)->format('Y-m-d') : null;

        $targetDate = $taskType === 'record'
            ? ($this->computeTargetDate($selectedDate, $validated['priority'] ?? null)?->format('Y-m-d') ?? $explicitDate)
            : $explicitDate;

        $dateLabel = $targetDate ? Carbon::parse($targetDate)->format('M j, Y') : 'Any day';

        $added = 0;
        $updated = 0;
        $reassigned = 0;

        foreach ($clientIds as $clientId) {
            /* One client + one task type per week is the existing rule, so a
               repeat submission moves the existing target rather than creating a
               duplicate the unique index would reject. */
            $target = $plan->targets()
                ->where('client_id', $clientId)
                ->where('task_type', $taskType)
                ->first();

            if ($target) {
                $previous = $target->assignedStaffDisplayName();

                $target->target_date = $targetDate;

                if ($target->assigned_staff_id !== $assignee->id) {
                    $target->assigned_staff_id = $assignee->id;
                    $target->assigned_staff_name = $assignee->name;
                    $reassigned++;

                    if (! $target->isPending()) {
                        ActivityLog::record(
                            $user,
                            'weekly_bookkeeping.target.reassigned',
                            sprintf(
                                '%s for %s reassigned from %s to %s.',
                                $target->taskLabel(),
                                $target->displayClientName(),
                                $previous !== '' ? $previous : 'Unassigned',
                                $assignee->name
                            ),
                            instance: null,
                            bookkeeping: $plan
                        );
                    }
                }

                $target->saveQuietly();
                $updated++;
            } else {
                $plan->targets()->create([
                    'client_id' => $clientId,
                    'task_type' => $taskType,
                    'target_date' => $targetDate,
                    'assigned_staff_id' => $assignee->id,
                    'assigned_staff_name' => $assignee->name,
                    'actual_status' => WeeklyBookkeepingTarget::ACTUAL_STATUS_PENDING,
                ]);

                $added++;

                ActivityLog::record(
                    $user,
                    'weekly_bookkeeping.target_added',
                    sprintf(
                        'Target added: %s — %s (Target date: %s, assigned to %s).',
                        $this->clientName($clientId),
                        $taskLabel,
                        $dateLabel,
                        $assignee->name
                    ),
                    instance: null,
                    bookkeeping: $plan
                );
            }
        }

        $plan->syncOverallStatus();

        ActivityLog::record(
            $user,
            'weekly_bookkeeping.targets_saved',
            sprintf(
                'Weekly target — %s assigned to %s (Target date: %s, %d client%s, %d added, %d updated, %d reassigned).',
                $taskLabel,
                $assignee->name,
                $dateLabel,
                count($clientIds),
                count($clientIds) === 1 ? '' : 's',
                $added,
                $updated,
                $reassigned
            ),
            instance: null,
            bookkeeping: $plan
        );

        $message = sprintf(
            '%s assigned to %s for %s – %s: %d client%s on %s.',
            $taskLabel,
            $assignee->name,
            $weekStart->format('M j, Y'),
            $weekEnd->format('M j, Y'),
            count($clientIds),
            count($clientIds) === 1 ? '' : 's',
            $dateLabel
        );

        if ($wasNew) {
            $message = 'Weekly target created. '.$message;
        }

        /* Back to the planner for the same week so the next staff member can be
           added without re-picking the week or rebuilding the form. */
        return redirect()
            ->route('admin.weekly-bookkeeping.create', ['week_start' => $weekStart->format('Y-m-d')])
            ->with('status', $message);
    }

    /**
     * One editable screen for a whole week: change the date or staff on any
     * pending task, remove tasks, and add new ones.
     */
    public function manage(WeeklyBookkeeping $bookkeeping): View
    {
        $this->authorizePlanManagement($bookkeeping);

        $bookkeeping->load(['targets.client', 'targets.assignedStaff']);

        $priority = array_flip(array_keys(WeeklyBookkeeping::TASK_TYPES));

        $targets = $bookkeeping->targets
            ->sortBy(fn (WeeklyBookkeepingTarget $t) => [
                $t->target_date?->format('Y-m-d') ?? '9999',
                $priority[$t->task_type] ?? 99,
                $t->displayClientName(),
            ])
            ->values();

        $draftAssignments = $targets->isEmpty()
            ? $this->previousWeekDraftAssignments($bookkeeping->week_start->copy()->startOfWeek(), $bookkeeping->week_end->copy()->startOfWeek(), auth()->user())
            : collect();

        return view('admin.weekly-bookkeeping.manage', [
            'bookkeeping' => $bookkeeping,
            'targets' => $targets,
            'clients' => $this->assignableClients(),
            'assignableStaff' => $this->assignableStaff(),
            'taskTypes' => WeeklyBookkeeping::TASK_TYPES,
            'draftAssignments' => $draftAssignments,
            'formAction' => route('admin.weekly-bookkeeping.update-plan', $bookkeeping),
            'formMethod' => 'PUT',
            'weekStart' => $bookkeeping->week_start->copy()->startOfWeek(),
            'weekEnd' => $bookkeeping->week_end->copy()->startOfWeek(),
            'isDraftWeek' => false,
        ]);
    }

    public function manageWeek(Request $request): View|RedirectResponse
    {
        $user = auth()->user();
        abort_unless($user !== null && $user->isOperational(), 403, 'Only operational accounts can edit weekly targets.');

        $validated = $request->validate([
            'week_start' => ['required', 'date'],
        ]);

        $weekStart = Carbon::parse($validated['week_start'])->startOfWeek();
        $weekEnd = $weekStart->copy()->endOfWeek();

        $plan = WeeklyBookkeeping::query()
            ->whereDate('week_start', $weekStart->format('Y-m-d'))
            ->first();

        if ($plan) {
            $this->authorizePlanManagement($plan);
            return redirect()->route('admin.weekly-bookkeeping.manage', $plan);
        }

        $draftAssignments = $this->previousWeekDraftAssignments($weekStart, $weekEnd, $user);

        return view('admin.weekly-bookkeeping.manage', [
            'bookkeeping' => null,
            'targets' => collect(),
            'clients' => $this->assignableClients(),
            'assignableStaff' => $this->assignableStaff(),
            'taskTypes' => WeeklyBookkeeping::TASK_TYPES,
            'draftAssignments' => $draftAssignments,
            'formAction' => route('admin.weekly-bookkeeping.update-plan-week'),
            'formMethod' => 'PUT',
            'weekStart' => $weekStart,
            'weekEnd' => $weekEnd,
            'isDraftWeek' => true,
        ]);
    }

    /**
     * Saves the edit screen in one transaction.
     *
     * Only Pending tasks can be changed or removed; once work has started the
     * task is locked so the history stays accurate. A client can hold one task
     * of each type per week, so a new row that repeats one is skipped.
     */
    public function updatePlan(Request $request, WeeklyBookkeeping $bookkeeping): RedirectResponse
    {
        $this->authorizePlanManagement($bookkeeping);

        $payload = $this->validatedPlanPayload($request, $bookkeeping->week_start->copy()->startOfWeek(), $bookkeeping->week_end->copy()->startOfWeek());

        $result = DB::transaction(function () use ($bookkeeping, $payload) {
            $locked = WeeklyBookkeeping::query()->whereKey($bookkeeping->id)->lockForUpdate()->firstOrFail();
            $this->authorizePlanManagement($locked);

            return $this->applyPlanPayload($locked, $payload, auth()->user(), false);
        });

        $message = sprintf(
            'Weekly target saved: %d updated, %d added, %d removed.',
            $result['updated'],
            $result['added'],
            $result['removed']
        );

        if ($result['skipped'] > 0) {
            $message .= sprintf(
                ' %d new task%s skipped because that client already has that task this week.',
                $result['skipped'],
                $result['skipped'] === 1 ? ' was' : 's were'
            );
        }

        return redirect()
            ->route('admin.weekly-bookkeeping.manage', $bookkeeping->fresh())
            ->with('status', $message);
    }

    public function updatePlanWeek(Request $request): RedirectResponse
    {
        $user = auth()->user();
        abort_unless($user !== null && $user->isOperational(), 403, 'Only operational accounts can edit weekly targets.');

        $weekInput = $request->validate([
            'week_start' => ['required', 'date'],
        ]);

        $weekStart = Carbon::parse($weekInput['week_start'])->startOfWeek();
        $weekEnd = $weekStart->copy()->endOfWeek();
        $payload = $this->validatedPlanPayload($request, $weekStart, $weekEnd);

        $plan = DB::transaction(function () use ($weekStart, $weekEnd, $payload, $user) {
            $existing = WeeklyBookkeeping::query()
                ->whereDate('week_start', $weekStart->format('Y-m-d'))
                ->lockForUpdate()
                ->first();

            if ($existing) {
                $this->authorizePlanManagement($existing);
            }

            if ($existing && $existing->targets()->exists()) {
                throw ValidationException::withMessages([
                    'week_start' => 'This week already has saved assignments. Reload the latest assignments before saving.',
                ]);
            }

            $plan = $existing ?? WeeklyBookkeeping::query()->create([
                'staff_id' => $user->id,
                'week_start' => $weekStart->format('Y-m-d'),
                'week_end' => $weekEnd->format('Y-m-d'),
                'status' => WeeklyBookkeeping::STATUS_NOT_STARTED,
            ]);

            $this->authorizePlanManagement($plan);
            $this->applyPlanPayload($plan, $payload, $user, true);

            return $plan;
        });

        return redirect()
            ->route('admin.weekly-bookkeeping.manage', $plan)
            ->with('status', 'Weekly target saved.');
    }

    /**
     * @return array{targets: array<int|string, mixed>, new: array<int, array{client_id:int,task_type:string,staff_id:int,date:?string}>}
     */
    private function validatedPlanPayload(Request $request, Carbon $from, Carbon $to): array
    {
        $dateRules = [
            'nullable',
            'date',
            'after_or_equal:'.$from->format('Y-m-d'),
            'before_or_equal:'.$to->format('Y-m-d'),
        ];

        $validated = $request->validate([
            'targets' => ['nullable', 'array'],
            'targets.*.assigned_staff_id' => ['nullable', 'integer', 'exists:users,id'],
            'targets.*.target_date' => $dateRules,
            'targets.*.remove' => ['nullable', 'boolean'],
            'new' => ['nullable', 'array'],
            'new.*.client_id' => ['nullable', 'integer', 'exists:users,id'],
            'new.*.task_type' => ['nullable', 'in:pickup,record,return,payment'],
            'new.*.assigned_staff_id' => ['nullable', 'integer', 'exists:users,id'],
            'new.*.target_date' => $dateRules,
        ]);

        $assignable = $this->assignableStaff()->keyBy('id');

        foreach ($validated['targets'] ?? [] as $id => $row) {
            $staffId = $row['assigned_staff_id'] ?? null;
            if ($staffId && ! $assignable->has((int) $staffId)) {
                throw ValidationException::withMessages([
                    "targets.$id.assigned_staff_id" => 'The selected account cannot be assigned a task.',
                ]);
            }
        }

        $newRows = [];
        foreach ($validated['new'] ?? [] as $index => $row) {
            $clientId = $row['client_id'] ?? null;
            $taskType = $row['task_type'] ?? null;
            $staffId = $row['assigned_staff_id'] ?? null;
            $date = $row['target_date'] ?? null;

            if (! $clientId && ! $taskType && ! $staffId && ! $date) {
                continue;
            }

            if (! $clientId || ! $taskType || ! $staffId) {
                throw ValidationException::withMessages([
                    "new.$index.client_id" => 'Each new task needs a client, a task type and a staff member.',
                ]);
            }

            if (! $assignable->has((int) $staffId)) {
                throw ValidationException::withMessages([
                    "new.$index.assigned_staff_id" => 'The selected account cannot be assigned a task.',
                ]);
            }

            $newRows[] = [
                'client_id' => (int) $clientId,
                'task_type' => $taskType,
                'staff_id' => (int) $staffId,
                'date' => $date ? Carbon::parse($date)->format('Y-m-d') : null,
            ];
        }

        if ($newRows !== []) {
            $wanted = array_values(array_unique(array_column($newRows, 'client_id')));
            $valid = User::query()
                ->whereIn('id', $wanted)
                ->where('role', User::ROLE_CLIENT)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();

            if (count($valid) !== count($wanted)) {
                throw ValidationException::withMessages([
                    'new' => 'One or more selected accounts are not clients.',
                ]);
            }
        }

        return [
            'targets' => $validated['targets'] ?? [],
            'new' => $newRows,
            'assignable' => $assignable,
        ];
    }

    /**
     * @param  array{targets: array<int|string, mixed>, new: array<int, array{client_id:int,task_type:string,staff_id:int,date:?string}>, assignable: \Illuminate\Support\Collection<int, User>}  $payload
     * @return array{updated:int,added:int,removed:int,skipped:int}
     */
    private function applyPlanPayload(WeeklyBookkeeping $bookkeeping, array $payload, ?User $user, bool $isNewPlan): array
    {
        $existing = $bookkeeping->targets()->get()->keyBy('id');
        $assignable = $payload['assignable'];

        $updated = 0;
        $removed = 0;
        $added = 0;
        $skipped = 0;

        foreach ($payload['targets'] as $id => $row) {
            $target = $existing->get((int) $id);
            if (! $target || ! $target->isPending()) {
                continue;
            }

            if (! empty($row['remove'])) {
                if ($target->attachment_path && Storage::disk($this->evidenceDisk())->exists($target->attachment_path)) {
                    Storage::disk($this->evidenceDisk())->delete($target->attachment_path);
                }

                $label = $target->taskLabel();
                $client = $target->displayClientName();
                $target->delete();
                $removed++;

                ActivityLog::record($user, 'weekly_bookkeeping.target_removed', "Target removed: {$client} � {$label}.", instance: null, bookkeeping: $bookkeeping);
                continue;
            }

            $changed = false;
            $newStaffId = ($row['assigned_staff_id'] ?? null) ? (int) $row['assigned_staff_id'] : null;
            if ($target->assigned_staff_id !== $newStaffId) {
                $previous = $target->assignedStaffDisplayName();
                $target->assigned_staff_id = $newStaffId;
                $target->assigned_staff_name = $newStaffId ? $assignable[$newStaffId]->name : null;
                $changed = true;

                ActivityLog::record($user, 'weekly_bookkeeping.target.reassigned', sprintf(
                    '%s for %s reassigned from %s to %s.',
                    $target->taskLabel(),
                    $target->displayClientName(),
                    $previous !== '' ? $previous : 'Unassigned',
                    $newStaffId ? $assignable[$newStaffId]->name : 'Unassigned'
                ), instance: null, bookkeeping: $bookkeeping);
            }

            $newDate = ($row['target_date'] ?? null) ? Carbon::parse($row['target_date'])->format('Y-m-d') : null;
            if ($newDate !== $target->target_date?->format('Y-m-d')) {
                $target->target_date = $newDate;
                $target->target_date_auto = false;
                $changed = true;
            }

            if ($changed) {
                $target->saveQuietly();
                $updated++;
            }
        }

        $taken = $bookkeeping->targets()->get()->map(fn ($t) => $t->client_id.':'.$t->task_type)->all();
        foreach ($payload['new'] as $row) {
            $key = $row['client_id'].':'.$row['task_type'];
            if (in_array($key, $taken, true)) {
                $skipped++;
                continue;
            }

            $bookkeeping->targets()->create([
                'client_id' => $row['client_id'],
                'task_type' => $row['task_type'],
                'target_date' => $row['date'],
                'assigned_staff_id' => $row['staff_id'],
                'assigned_staff_name' => $assignable[$row['staff_id']]->name,
                'actual_status' => WeeklyBookkeepingTarget::ACTUAL_STATUS_PENDING,
            ]);

            $taken[] = $key;
            $added++;

            ActivityLog::record($user, 'weekly_bookkeeping.target_added', sprintf(
                'Target added: %s � %s (Target date: %s, assigned to %s).',
                $this->clientName($row['client_id']),
                WeeklyBookkeepingTarget::TASK_TYPES[$row['task_type']] ?? $row['task_type'],
                $row['date'] ? Carbon::parse($row['date'])->format('M j, Y') : 'Any day',
                $assignable[$row['staff_id']]->name
            ), instance: null, bookkeeping: $bookkeeping);
        }

        $bookkeeping->syncOverallStatus();

        ActivityLog::record($user, 'weekly_bookkeeping.targets_saved', sprintf(
            $isNewPlan ? 'Weekly target for %s � %s created from draft (%d updated, %d added, %d removed).' : 'Weekly target for %s � %s edited (%d updated, %d added, %d removed).',
            $bookkeeping->week_start->format('M j, Y'),
            $bookkeeping->week_end->format('M j, Y'),
            $updated,
            $added,
            $removed
        ), instance: null, bookkeeping: $bookkeeping);

        return compact('updated', 'added', 'removed', 'skipped');
    }

    public function showTask(WeeklyBookkeeping $bookkeeping, WeeklyBookkeepingTarget $target): \Illuminate\Http\JsonResponse
    {
        $this->authorizeManageTarget($target);

        if ($target->weekly_bookkeeping_id !== $bookkeeping->id) {
            abort(404);
        }

        $target->loadMissing(['client', 'assignedStaff', 'performedBy', 'weeklyBookkeeping']);

        $user = auth()->user();
        $isOversight = $user->isAdmin() || $user->isSupervisor();
        $isOwnTask = $target->isAssignedTo($user);
        $canManage = $isOversight || $bookkeeping->isOwnedBy($user) || $isOwnTask;

        $history = $bookkeeping->history()
            ->with('user')
            ->latest()
            ->get()
            ->filter(function ($entry) use ($target) {
                $desc = (string) $entry->description;

                return str_contains($desc, $target->displayClientName())
                    || str_contains($desc, $target->taskLabel());
            })
            ->values()
            ->map(function ($entry) {
                return [
                    'id' => $entry->id,
                    'action' => $entry->action,
                    'description' => $entry->description,
                    'user_name' => $entry->user?->name,
                    'created_at' => $entry->created_at?->format('M j, Y g:i A'),
                ];
            });

        $evidence = null;
        if ($target->attachment_path) {
            $evidence = [
                'name' => $target->attachment_name,
                'has' => true,
                'view_url' => route('admin.weekly-bookkeeping.view-attachment', [$bookkeeping, $target]),
                'download_url' => route('admin.weekly-bookkeeping.download-attachment', [$bookkeeping, $target]),
            ];
        }

        return response()->json([
            'target' => [
                'id' => $target->id,
                'bookkeeping_id' => $bookkeeping->id,
                'client_name' => $target->displayClientName(),
                'task_type' => $target->task_type,
                'task_label' => $target->taskLabel(),
                'assigned_staff' => $target->assignedStaffDisplayName() ?: null,
                'target_date' => $target->target_date?->format('Y-m-d'),
                'target_date_label' => $target->target_date?->format('M j, Y'),
                'date_auto' => $target->dateIsAutomatic(),
                'status' => $target->actual_status,
                'status_label' => $target->effectiveStatusLabel(),
                'notes' => $target->notes,
                'started_at' => $target->started_at?->format('M j, Y g:i A'),
                'ended_at' => $target->ended_at?->format('M j, Y g:i A'),
                'performed_by' => $target->performedByDisplayName() ?: null,
                'performed_by_role' => $target->performed_by_role,
                'duration' => $target->durationHuman(),
                'timing_label' => $target->timingLabel(),
                'is_pending' => $target->isPending(),
                'is_in_progress' => $target->isInProgress(),
                'is_completed' => $target->isCompleted(),
                'is_payment' => $target->task_type === 'payment',
                'payment_method' => $target->payment_method,
                'payment_method_label' => $target->paymentMethodLabel(),
                'payment_at' => $target->payment_at?->format('Y-m-d'),
                'payment_at_label' => $target->payment_at?->format('M j, Y'),
                'payment_reference' => $target->payment_reference,
                'payment_label' => $target->paymentLabel(),
                'payment_detail' => $target->paymentDetail(),
                'can_manage' => $canManage,
                'can_reassign' => $isOversight,
            ],
            'evidence' => $evidence,
            'history' => $history,
            'routes' => [
                'start' => $target->isPending() && $canManage ? route('admin.weekly-bookkeeping.start-target', [$bookkeeping, $target]) : null,
                'complete' => $target->isInProgress() && $canManage ? route('admin.weekly-bookkeeping.complete-target', [$bookkeeping, $target]) : null,
                'update_target' => $canManage ? route('admin.weekly-bookkeeping.update-target', [$bookkeeping, $target]) : null,
                'reassign' => $isOversight ? route('admin.weekly-bookkeeping.reassign-target', [$bookkeeping, $target]) : null,
                'upload' => $canManage && $target->isInProgress() ? route('admin.weekly-bookkeeping.upload-attachment', [$bookkeeping, $target]) : null,
            ],
            'payment_methods' => WeeklyBookkeepingTarget::PAYMENT_METHODS,
            'assignable_staff' => $isOversight ? $this->assignableStaff()->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values() : [],
        ]);
    }

    public function show(WeeklyBookkeeping $bookkeeping): View
    {
        $this->authorizeManage($bookkeeping);

        $bookkeeping->load('staff', 'targets.client', 'targets.assignedStaff', 'targets.performedBy', 'history.user');

        $user = auth()->user();
        $seesAll = $user->isAdmin() || $user->isSupervisor();
        $canManage = $seesAll || $bookkeeping->isOwnedBy($user) || $bookkeeping->isAssignedTo($user);
        $canReassign = $seesAll;

        // Plain staff only ever see the work assigned to them, matching the
        // tracker, so the plan screen cannot leak another person's clients.
        $visibleTargets = $seesAll || $bookkeeping->isOwnedBy($user)
            ? $bookkeeping->targets
            : $bookkeeping->targets->filter(
                fn (WeeklyBookkeepingTarget $t) => $t->isAssignedTo($user) || $t->performed_by_id === $user->id
            );

        $planTargets = $visibleTargets->sortBy(function (WeeklyBookkeepingTarget $t) {
            return ($t->client?->name ?: '').'|'.$t->task_type;
        });

        return view('admin.weekly-bookkeeping.show', [
            'bookkeeping' => $bookkeeping,
            'targets' => $planTargets,
            'taskTypes' => WeeklyBookkeeping::TASK_TYPES,
            'canManage' => $canManage,
            'canReassign' => $canReassign,
            'assignableStaff' => $this->assignableStaff(),
            'paymentMethods' => WeeklyBookkeepingTarget::PAYMENT_METHODS,
            'badgeClasses' => [
                WeeklyBookkeeping::STATUS_NOT_STARTED => 'badge-neutral',
                WeeklyBookkeeping::STATUS_IN_PROGRESS => 'badge-info',
                WeeklyBookkeeping::STATUS_COMPLETED => 'badge-success',
                WeeklyBookkeeping::STATUS_DELAYED => 'badge-warn',
            ],
            'eventLabels' => [
                'weekly_bookkeeping.created' => 'Weekly target created',
                'weekly_bookkeeping.target_added' => 'Target added',
                'weekly_bookkeeping.target_removed' => 'Target removed',
                'weekly_bookkeeping.targets_saved' => 'Targets saved',
                'weekly_bookkeeping.target.started' => 'Actual work started',
                'weekly_bookkeeping.target.completed' => 'Actual work completed',
                'weekly_bookkeeping.target.reassigned' => 'Task reassigned',
                'weekly_bookkeeping.attachment_uploaded' => 'Evidence uploaded',
                'weekly_bookkeeping.attachment_replaced' => 'Evidence replaced',
                'weekly_bookkeeping.owner_updated' => 'Target owner changed',
            ],
        ]);
    }

    public function history(WeeklyBookkeeping $bookkeeping): View
    {
        $this->authorizeManage($bookkeeping);

        $bookkeeping->load('staff', 'targets.client', 'history.user');

        $user = auth()->user();
        $seesAll = $user->isAdmin() || $user->isSupervisor() || $bookkeeping->isOwnedBy($user);

        $history = $bookkeeping->history;

        if (! $seesAll) {
            // The trail names clients and colleagues, so plain staff see only the
            // entries that concern their own tasks.
            $mine = $bookkeeping->targets
                ->filter(fn (WeeklyBookkeepingTarget $t) => $t->isAssignedTo($user) || $t->performed_by_id === $user->id)
                ->pluck('client_id')
                ->map(fn ($id) => $this->clientName($id));

            $history = $history->filter(function (ActivityLog $entry) use ($user, $mine) {
                return $entry->user_id === $user->id
                    || collect($mine)->contains(fn ($name) => str_contains((string) $entry->description, $name));
            })->values();
        }

        return view('admin.weekly-bookkeeping.history', [
            'bookkeeping' => $bookkeeping,
            'history' => $history,
            'taskTypes' => WeeklyBookkeeping::TASK_TYPES,
            'badgeClasses' => [
                WeeklyBookkeeping::STATUS_NOT_STARTED => 'badge-neutral',
                WeeklyBookkeeping::STATUS_IN_PROGRESS => 'badge-info',
                WeeklyBookkeeping::STATUS_COMPLETED => 'badge-success',
                WeeklyBookkeeping::STATUS_DELAYED => 'badge-warn',
            ],
            'eventLabels' => [
                'weekly_bookkeeping.created' => 'Weekly target created',
                'weekly_bookkeeping.target_added' => 'Target added',
                'weekly_bookkeeping.target_removed' => 'Target removed',
                'weekly_bookkeeping.targets_saved' => 'Targets saved',
                'weekly_bookkeeping.target.started' => 'Actual work started',
                'weekly_bookkeeping.target.completed' => 'Actual work completed',
                'weekly_bookkeeping.target.reassigned' => 'Task reassigned',
                'weekly_bookkeeping.attachment_uploaded' => 'Evidence uploaded',
                'weekly_bookkeeping.attachment_replaced' => 'Evidence replaced',
                'weekly_bookkeeping.owner_updated' => 'Target owner changed',
            ],
        ]);
    }

    public function updateOwner(Request $request, WeeklyBookkeeping $bookkeeping): RedirectResponse
    {
        $user = auth()->user();
        abort_unless($user->isAdmin() || $user->isSupervisor(), 403, 'Only admins or supervisors can change the target owner.');

        $validated = $request->validate([
            'staff_id' => ['required', 'integer', 'exists:users,id'],
        ]);

        $newOwner = User::query()
            ->whereKey($validated['staff_id'])
            ->whereIn('role', [User::ROLE_STAFF, User::ROLE_SUPERVISOR, User::ROLE_ADMIN])
            ->whereNull('deleted_at')
            ->first();

        if (! $newOwner) {
            return back()->withErrors(['staff_id' => 'The selected account cannot own weekly targets.']);
        }

        if ($bookkeeping->staff_id === $newOwner->id) {
            return back()->with('status', "{$newOwner->name} is already the target owner.");
        }

        $previousName = $bookkeeping->displayOwnerName();
        $bookkeeping->update(['staff_id' => $newOwner->id]);

        ActivityLog::record(
            auth()->user(),
            'weekly_bookkeeping.owner_updated',
            "Target owner changed from {$previousName} to {$newOwner->name}.",
            instance: null,
            bookkeeping: $bookkeeping
        );

        return back()->with('status', 'Target owner updated.');
    }

    public function updateTarget(Request $request, WeeklyBookkeeping $bookkeeping, WeeklyBookkeepingTarget $target): RedirectResponse
    {
        $this->authorizeManageTarget($target);

        $user = auth()->user();
        $isOversight = $user->isAdmin() || $user->isSupervisor();

        /* Remarks are the one field that stays writable once the actual work has
           started: the assigned staff member keeps explaining what happened for as
           long as the task is In Progress, which is exactly when a remark is worth
           writing. This is an exception for the `notes` column alone — the target
           date, the balance columns, the assignment and the completion status all
           stay behind the pending lock they have always had. */
        $canEditRemarks = $target->isPending()
            || $isOversight
            || ($target->isInProgress() && $target->isAssignedTo($user));

        if (! $canEditRemarks) {
            return back()->withErrors(['action' => 'This task is finalized, so its remarks are read-only.']);
        }

        /* Balance columns are validated inside `targetWorkflowAttributes`, and
           only when the submitted form actually carried them. */
        $validated = $request->validate([
            'target_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:1000'],
            'selected_date' => ['nullable', 'date'],
            'priority' => ['nullable', 'string', 'in:low,medium,high'],
        ]);

        /* The submitted date, falling back to what is already stored so a
           remarks-only save never blanks the deadline. */
        $targetDate = $validated['target_date'] ?? $target->target_date?->format('Y-m-d');

        /* Record deadlines are derived: when both a picked date and a priority are
           submitted, recompute. Every other task type just uses the submitted
           target_date (or keeps the stored one). */
        if ($target->task_type === 'record'
            && filled($validated['selected_date'] ?? null)
            && filled($validated['priority'] ?? null)) {
            $computed = $this->computeTargetDate(
                Carbon::parse($validated['selected_date']),
                $validated['priority']
            );

            if ($computed) {
                $targetDate = $computed->format('Y-m-d');
            }
        }

        /* A target date may only move inside the plan's own week, so a week can
           never end up holding work that belongs to another one. */
        if ($targetDate !== null) {
            $weekStart = $bookkeeping->week_start->copy()->startOfDay();
            $weekEnd = $bookkeeping->week_end->copy()->endOfDay();
            $parsed = Carbon::parse($targetDate)->startOfDay();

            if ($parsed->lt($weekStart) || $parsed->gt($weekEnd)) {
                return back()->withErrors([
                    'target_date' => 'The target date must fall between '
                        .$weekStart->format('M j, Y').' and '.$weekEnd->format('M j, Y').'.',
                ]);
            }
        }

        /* The date itself only moves while the task is still pending (or under
           oversight). The remarks exception above deliberately does not extend
           to it. */
        $canUpdateDate = $target->isPending() || $isOversight;
        $dateChanged = $targetDate !== null && $targetDate !== $target->target_date?->format('Y-m-d');

        if ($dateChanged && ! $canUpdateDate) {
            return back()->withErrors([
                'action' => 'Target date can only be changed while the task is pending.',
            ]);
        }

        $attributes = $this->targetWorkflowAttributes($request, $target, $targetDate);

        /* Only write the remarks when the form actually carried them. A save that
           is about something else must never blank a remark that is already on
           the task, and the remarks editor sends `notes` on its own. */
        if ($request->has('notes')) {
            $notes = trim((string) ($validated['notes'] ?? ''));
            $attributes['notes'] = $notes === '' ? null : $notes;
        }

        if ($canUpdateDate) {
            $attributes['target_date'] = $targetDate;
        }

        $target->update($attributes);

        $refreshed = $target->task_type === 'pickup'
            ? $target->resequenceFrom($targetDate, fn ($sibling) => $this->mayManageTarget($sibling))
            : [];

        $message = "Target updated: {$target->displayClientName()} — {$target->taskLabel()} (Target date: "
            .($target->target_date?->format('M j, Y') ?? 'Any day').').';

        if ($refreshed !== []) {
            $labels = array_map(
                fn ($taskType) => WeeklyBookkeepingTarget::SEQUENCE_LABELS[$taskType] ?? $taskType,
                $refreshed
            );

            $message .= ' Rescheduled to match the new Pick-Up date: '.implode(', ', $labels).'.';
        }

        ActivityLog::record(
            auth()->user(),
            'weekly_bookkeeping.targets_saved',
            $message,
            instance: null,
            bookkeeping: $bookkeeping
        );

        return back()->with('status', $refreshed === [] ? 'Target updated.' : 'Target updated and later stages rescheduled.');
    }

    public function startTarget(WeeklyBookkeeping $bookkeeping, WeeklyBookkeepingTarget $target): RedirectResponse
    {
        $this->authorizeManageTarget($target);

        try {
            $target->startProcessing(auth()->user());
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['action' => $e->getMessage()]);
        }

        ActivityLog::record(
            auth()->user(),
            'weekly_bookkeeping.target.started',
            "{$target->taskLabel()} started for {$target->displayClientName()} at {$target->started_at->format('g:i A')}.",
            instance: null,
            bookkeeping: $bookkeeping
        );

        return back()->with('status', "{$target->taskLabel()} marked as in progress.");
    }

    public function completeTarget(Request $request, WeeklyBookkeeping $bookkeeping, WeeklyBookkeepingTarget $target): RedirectResponse
    {
        $this->authorizeManageTarget($target);

        $validated = $request->validate([
            'payment_method' => ['nullable', 'in:'.implode(',', array_keys(WeeklyBookkeepingTarget::PAYMENT_METHODS))],
            'paid_at' => ['nullable', 'date'],
            'payment_reference' => ['nullable', 'string', 'max:255'],
        ]);

        if ($request->hasFile('attachment')) {
            $file = $request->file('attachment');

            try {
                $this->validateAttachment($file, $target->task_type);
            } catch (\InvalidArgumentException $e) {
                throw ValidationException::withMessages(['attachment' => $e->getMessage()]);
            }

            $path = $this->storeEvidence($file, $target->task_type);

            if ($target->attachment_path) {
                try {
                    Storage::disk($this->evidenceDisk())->delete($target->attachment_path);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            $target->attachment_path = $path;
            $target->attachment_name = $file->getClientOriginalName();
            $target->attachment_mime = $file->getMimeType();
        }

        if ($target->requiresAttachment() && ! $target->attachment_path) {
            return back()->withErrors(['action' => "{$target->attachmentHint()} is required to complete this task."]);
        }

        try {
            $target->complete(
                auth()->user(),
                $validated['payment_method'] ?? null,
                isset($validated['paid_at']) ? Carbon::parse($validated['paid_at']) : null,
                $validated['payment_reference'] ?? null
            );
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['action' => $e->getMessage()]);
        }

        $performer = $target->performedByDisplayName();
        $duration = $target->durationHuman();
        $proof = $target->attachment_name;

        $description = "{$target->taskLabel()} {$target->effectiveStatusLabel()} for {$target->displayClientName()} by {$performer}."
            . ($target->timingLabel() ? " {$target->timingLabel()}." : '')
            . ($duration ? " Duration: {$duration}." : '')
            . ($proof ? " Evidence: {$proof}." : '');

        ActivityLog::record(
            auth()->user(),
            'weekly_bookkeeping.target.completed',
            $description,
            instance: null,
            bookkeeping: $bookkeeping
        );

        return back()->with('status', "{$target->taskLabel()} {$target->effectiveStatusLabel()}.");
    }

    /**
     * Reassigns a single task to different staff. Kept separate from saving the
     * whole weekly plan so a supervisor can correct ownership on one task, which
     * is the accountability trail the workbook relies on.
     */
    public function reassignTarget(Request $request, WeeklyBookkeeping $bookkeeping, WeeklyBookkeepingTarget $target): RedirectResponse
    {
        $user = auth()->user();
        abort_unless($user->isAdmin() || $user->isSupervisor(), 403, 'Only admins or supervisors can reassign tasks.');

        $validated = $request->validate([
            'assigned_staff_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $newAssignee = $this->assignableStaff()->firstWhere('id', (int) ($validated['assigned_staff_id'] ?? 0));

        if ($validated['assigned_staff_id'] && ! $newAssignee) {
            return back()->withErrors(['assigned_staff_id' => 'The selected account cannot be assigned a weekly task.']);
        }

        $previous = $target->assignedStaffDisplayName();

        $target->update([
            'assigned_staff_id' => $newAssignee?->id,
            'assigned_staff_name' => $newAssignee?->name,
        ]);

        ActivityLog::record(
            $user,
            'weekly_bookkeeping.target.reassigned',
            sprintf(
                '%s for %s reassigned from %s to %s.',
                $target->taskLabel(),
                $target->displayClientName(),
                $previous !== '' ? $previous : 'Unassigned',
                $newAssignee?->name ?? 'Unassigned'
            ),
            instance: null,
            bookkeeping: $bookkeeping
        );

        return back()->with('status', "{$target->taskLabel()} reassigned to ".($newAssignee?->name ?? 'Unassigned').'.');
    }

    public function uploadAttachment(Request $request, WeeklyBookkeeping $bookkeeping, WeeklyBookkeepingTarget $target): RedirectResponse|JsonResponse
    {
        $this->authorizeManageTarget($target);

        if ($target->isCompleted()) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Cannot upload evidence to a completed task.',
                    'errors' => ['attachment' => ['Cannot upload evidence to a completed task.']],
                ], 422);
            }

            return back()->withErrors(['action' => 'Cannot upload evidence to a completed task.']);
        }

        $validated = $request->validate([
            'attachment' => ['required', 'file', 'max:20480'],
        ]);

        $file = $validated['attachment'];

        /* A disallowed type used to escape validateAttachment() as an
           InvalidArgumentException and surface as a 500. Turn it back into a
           field-level validation error so the user just picks another file. */
        try {
            $this->validateAttachment($file, $target->task_type);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['attachment' => $e->getMessage()]);
        }

        $path = $this->storeEvidence($file, $target->task_type);

        if ($target->attachment_path) {
            try {
                Storage::disk($this->evidenceDisk())->delete($target->attachment_path);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $target->update([
            'attachment_path' => $path,
            'attachment_name' => $file->getClientOriginalName(),
            'attachment_mime' => $file->getMimeType(),
        ]);

        ActivityLog::record(
            auth()->user(),
            'weekly_bookkeeping.attachment_uploaded',
            "Uploaded {$target->attachmentHint()} for {$target->taskLabel()} — {$target->displayClientName()} ({$file->getClientOriginalName()}).",
            instance: null,
            bookkeeping: $bookkeeping
        );

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Evidence uploaded.',
                'status' => 'Evidence uploaded.',
                'evidence' => [
                    'name' => $target->attachment_name,
                    'has' => true,
                    'view_url' => route('admin.weekly-bookkeeping.view-attachment', [$bookkeeping, $target]),
                    'download_url' => route('admin.weekly-bookkeeping.download-attachment', [$bookkeeping, $target]),
                ],
                'target' => [
                    'id' => $target->id,
                    'is_pending' => $target->isPending(),
                    'is_in_progress' => $target->isInProgress(),
                    'is_completed' => $target->isCompleted(),
                    'status' => $target->actual_status,
                    'status_label' => $target->effectiveStatusLabel(),
                ],
            ]);
        }

        return back()->with('status', 'Evidence uploaded.');
    }

    public function replaceAttachment(Request $request, WeeklyBookkeeping $bookkeeping, WeeklyBookkeepingTarget $target): RedirectResponse
    {
        $this->authorizeManageTarget($target);

        $validated = $request->validate([
            'attachment' => ['required', 'file', 'max:20480'],
        ]);

        $file = $validated['attachment'];
        try {
            $this->validateAttachment($file, $target->task_type);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['attachment' => $e->getMessage()]);
        }

        $path = $this->storeEvidence($file, $target->task_type);

        if ($target->attachment_path) {
            try {
                Storage::disk($this->evidenceDisk())->delete($target->attachment_path);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $target->update([
            'attachment_path' => $path,
            'attachment_name' => $file->getClientOriginalName(),
            'attachment_mime' => $file->getMimeType(),
        ]);

        ActivityLog::record(
            auth()->user(),
            'weekly_bookkeeping.attachment_replaced',
            "Replaced {$target->attachmentHint()} for {$target->taskLabel()} — {$target->displayClientName()} ({$file->getClientOriginalName()}).",
            instance: null,
            bookkeeping: $bookkeeping
        );

        return back()->with('status', 'Evidence replaced.');
    }

    public function downloadAttachment(WeeklyBookkeeping $bookkeeping, WeeklyBookkeepingTarget $target): StreamedResponse
    {
        $this->authorizeManageTarget($target);

        abort_unless($target->attachment_path, 404);

        try {
            return Storage::disk($this->evidenceDisk())->download($target->attachment_path, $target->attachment_name);
        } catch (\Throwable $e) {
            report($e);
            abort(404, 'Evidence file could not be retrieved.');
        }
    }

    public function viewAttachment(WeeklyBookkeeping $bookkeeping, WeeklyBookkeepingTarget $target): RedirectResponse|StreamedResponse
    {
        $this->authorizeManageTarget($target);

        abort_unless($target->attachment_path, 404);

        $disk = Storage::disk($this->evidenceDisk());

        // Try a temporary (presigned) URL for remote disks so the browser
        // fetches directly from the storage provider. If that is unsupported or
        // fails, fall back to streaming the file through Laravel.
        if (config("filesystems.disks.{$this->evidenceDisk()}.driver") !== 'local') {
            try {
                $temporaryUrl = $disk->temporaryUrl($target->attachment_path, now()->addMinutes(30));

                return redirect($temporaryUrl)->withHeaders([
                    'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                    'Pragma' => 'no-cache',
                ]);
            } catch (\Throwable $e) {
                report($e);
                // Fall through to stream through Laravel below.
            }
        }

        try {
            return $disk->response($target->attachment_path, $target->attachment_name, [
                'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
                'Pragma' => 'no-cache',
            ]);
        } catch (\Throwable $e) {
            report($e);
            abort(404, 'Evidence file could not be retrieved.');
        }
    }

    public function destroyTarget(WeeklyBookkeeping $bookkeeping, WeeklyBookkeepingTarget $target): RedirectResponse
    {
        $this->authorizeManageTarget($target);

        if (! $target->isPending()) {
            return back()->withErrors(['action' => 'Cannot delete a target with actual work recorded. Remove it from the weekly target list instead (history is preserved).']);
        }

        if ($target->attachment_path && Storage::disk($this->evidenceDisk())->exists($target->attachment_path)) {
            Storage::disk($this->evidenceDisk())->delete($target->attachment_path);
        }

        $clientName = $target->displayClientName();
        $taskLabel = $target->taskLabel();

        $target->delete();
        $bookkeeping->syncOverallStatus();

        ActivityLog::record(
            auth()->user(),
            'weekly_bookkeeping.target_removed',
            "Target removed: {$clientName} — {$taskLabel}.",
            instance: null,
            bookkeeping: $bookkeeping
        );

        return back()->with('status', 'Target removed.');
    }

    public function destroy(WeeklyBookkeeping $bookkeeping): RedirectResponse
    {
        abort_unless(auth()->user()->isAdmin(), 403, 'Only admins can delete weekly targets.');

        foreach ($bookkeeping->targets as $target) {
            if ($target->attachment_path && Storage::disk($this->evidenceDisk())->exists($target->attachment_path)) {
                Storage::disk($this->evidenceDisk())->delete($target->attachment_path);
            }
        }

        $weekLabel = $bookkeeping->week_start?->format('M j, Y');
        $targetCount = $bookkeeping->targets()->count();

        $bookkeeping->delete();

        ActivityLog::record(
            auth()->user(),
            'admin.weekly_bookkeeping_deleted',
            "Deleted weekly target plan for week of {$weekLabel} ({$targetCount} target tasks).",
            instance: null,
            bookkeeping: null
        );

        return redirect()->route('admin.weekly-bookkeeping.index')->with('status', 'Weekly target plan deleted.');
    }

    private function authorizePlanManagement(WeeklyBookkeeping $bookkeeping): void
    {
        $user = auth()->user();

        abort_if($user === null, 403, 'Authentication is required.');
        abort_unless($user->isOperational(), 403, 'Only operational accounts can edit weekly targets.');
        abort_unless($user->isAdminOrSupervisor() || $bookkeeping->isOwnedBy($user), 403, 'You are not authorized to manage this weekly target plan.');
    }

    private function isWeeklyBookkeepingWeekStartUniqueViolation(QueryException $e): bool
    {
        $sqlState = (string) ($e->errorInfo[0] ?? $e->getCode());
        $driverCode = (int) ($e->errorInfo[1] ?? 0);
        $message = strtolower($e->getMessage());

        $isUnique = in_array($sqlState, ['23000', '23505'], true)
            || in_array($driverCode, [1062, 19, 2067, 1555, 2601, 2627], true)
            || str_contains($message, 'unique constraint failed')
            || str_contains($message, 'duplicate entry')
            || str_contains($message, 'unique');

        if (! $isUnique) {
            return false;
        }

        $hasWeekStart = str_contains($message, 'week_start');
        $hasWeeklyTable = str_contains($message, 'weekly_bookkeeping');

        if (! $hasWeekStart) {
            return false;
        }

        $pgsqlConstraint = in_array($sqlState, ['23505'], true)
            || str_contains($message, 'weekly_bookkeeping_week_start_unique')
            || str_contains($message, 'weekly_bookkeeping_week_start_date_unique')
            || str_contains($message, 'weekly_bookkeeping.week_start_unique');

        return $hasWeeklyTable || $pgsqlConstraint;
    }
    private function authorizeManage(WeeklyBookkeeping $bookkeeping): void
    {
        $user = auth()->user();
        abort_unless($user->isAdmin() || $user->isSupervisor() || $bookkeeping->isAssignedTo($user), 403, 'You are not assigned to this weekly target plan.');
    }

    /**
     * Task-level accountability: a staff member may only work on tasks assigned
     * to them, which is what keeps a Record-only bookkeeper out of Pick-Up,
     * Return and Payment work. Admins and supervisors cover the whole week.
     */
    private function authorizeManageTarget(WeeklyBookkeepingTarget $target): void
    {
        $target->loadMissing('weeklyBookkeeping');

        abort_unless(
            $this->mayManageTarget($target),
            403,
            "This task is assigned to ".($target->assignedStaffDisplayName() !== '' ? $target->assignedStaffDisplayName() : 'someone else').'.'
        );

        $this->authorizeManage($target->weeklyBookkeeping);
    }

    /**
     * The same rule as `authorizeManageTarget`, phrased as a question so the
     * Pick-Up reschedule can check it for each sibling stage before touching it.
     */
    private function mayManageTarget(WeeklyBookkeepingTarget $target): bool
    {
        $user = auth()->user();

        if ($user->isAdmin() || $user->isSupervisor()) {
            return true;
        }

        return $target->isAssignedTo($user);
    }

    /**
     * The target-date origin flag and the balance columns, kept together so the
     * weekly and period edit endpoints stay in step.
     *
     * A date is only marked manual when the submitted value actually differs from
     * what is stored, so re-saving an unchanged form does not quietly strip the
     * automatic flag off a suggested date.
     *
     * Balance columns are written only when the form carried them, and are
     * cleared once the status is no longer With Balance, so a stale amount cannot
     * outlive the status that gave it meaning.
     *
     * @return array<string, mixed>
     */
    private function targetWorkflowAttributes(
        Request $request,
        WeeklyBookkeepingTarget $target,
        ?string $targetDate,
    ): array {
        $attributes = [];

        if ($request->has('target_date') && $targetDate !== $target->target_date?->format('Y-m-d')) {
            $attributes['target_date_auto'] = false;
        }

        if (! $request->has('payment_status')) {
            return $attributes;
        }

        $validated = $request->validate([
            'payment_status' => ['nullable', Rule::in(array_keys(WeeklyBookkeepingTarget::PAYMENT_STATUSES))],
            'balance_amount' => ['nullable', 'numeric', 'min:0', 'required_if:payment_status,with_balance'],
            'balance_note' => ['nullable', 'string', 'max:500'],
        ]);

        $withBalance = $validated['payment_status'] === WeeklyBookkeepingTarget::PAYMENT_STATUS_WITH_BALANCE;

        return [
            ...$attributes,
            'payment_status' => $validated['payment_status'] ?? null,
            'balance_amount' => $withBalance ? ($validated['balance_amount'] ?? null) : null,
            'balance_note' => $withBalance ? ($validated['balance_note'] ?? null) : null,
        ];
    }

    private function clientName(int $clientId): string
    {
        $client = User::query()->whereKey($clientId)->first(['id', 'name', 'business_name']);

        return $client?->business_name ?: $client?->name ?: 'Client #'.$clientId;
    }

    private function evidenceDisk(): string
    {
        return (string) config('filesystems.evidence_disk', 'local');
    }

    private function storeEvidence(\Illuminate\Http\UploadedFile $file, string $taskType): string
    {
        try {
            $path = $file->store("weekly-bookkeeping/{$taskType}", $this->evidenceDisk());
        } catch (\Throwable $e) {
            report($e);
            throw ValidationException::withMessages([
                'attachment' => 'Evidence upload failed: '.$e->getMessage(),
            ]);
        }

        return $path;
    }

    private function validateAttachment(\Illuminate\Http\UploadedFile $file, string $taskType): void
    {
        $allowedMimes = [
            'pickup' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'record' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf', 'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'return' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'payment' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf', 'application/msword', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        ];

        $mime = $file->getMimeType();
        if (! in_array($mime, $allowedMimes[$taskType] ?? [], true)) {
            throw new \InvalidArgumentException('Invalid file type for this task.');
        }
    }
}
