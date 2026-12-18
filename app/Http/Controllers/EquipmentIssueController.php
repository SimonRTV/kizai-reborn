<?php

namespace App\Http\Controllers;

use App\Actions\ConditionReports\SerializeConditionReports;
use App\Actions\Issues\AssignEquipmentIssue;
use App\Actions\Issues\ReportEquipmentIssue;
use App\Actions\Issues\ResolveEquipmentIssue;
use App\Actions\Issues\UpdateEquipmentIssueDetails;
use App\Actions\Maintenance\CompletePreventiveMaintenance;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\StationCapability;
use App\Http\Requests\Operations\AssignEquipmentIssueRequest;
use App\Http\Requests\Operations\CompleteEquipmentIssueRequest;
use App\Http\Requests\Operations\IndexEquipmentIssueRequest;
use App\Http\Requests\Operations\ResolveEquipmentIssueRequest;
use App\Http\Requests\Operations\StoreEquipmentIssueRequest;
use App\Http\Requests\Operations\UpdateEquipmentIssueDetailsRequest;
use App\Models\ConditionReport;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Station;
use App\Models\User;
use App\Policies\EquipmentIssuePolicy;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

class EquipmentIssueController extends Controller
{
    /** Number of issues per page of the queue. */
    private const PER_PAGE = 20;

    /** Number of out-of-service items without an open issue listed above the queue. */
    private const OUT_OF_SERVICE_LIMIT = 50;

    private const EQUIPMENT_COLUMNS = 'id,asset_tag,name,condition,lifecycle_status,custody_status,current_location_id';

    public function index(IndexEquipmentIssueRequest $request, SerializeConditionReports $serializeConditionReports): Response
    {
        $station = $this->currentStation($request);
        $status = $request->status();
        $type = $request->type();
        /** @var User $user */
        $user = $request->user();
        $seesWholeQueue = $request->seesWholeQueue();

        $issues = $station->equipmentIssues()
            ->when($status !== IndexEquipmentIssueRequest::ALL, fn (Builder $query): Builder => $query->where('status', $status))
            ->when($type !== null, fn (Builder $query): Builder => $query->where('type', $type))
            ->when($request->onlyAssignedToMe(), fn (Builder $query): Builder => $query->whereHas('assignees', fn (Builder $query): Builder => $query->whereKey($user->id)))
            ->with([
                'assignees:id,name',
                'equipmentItem' => fn (BelongsTo $query): BelongsTo => $query
                    ->select(explode(',', self::EQUIPMENT_COLUMNS))
                    ->withCount(['issues as open_issues_count' => fn (Builder $query): Builder => $query->where('status', EquipmentIssueStatus::Open)]),
                'reservation:id,title,requested_by_id,responsible_user_id',
                'openedBy:id,name',
                'resolvedBy:id,name',
                'conditionReport.attachments',
                'conditionReport.actor:id,name',
                'conditionReport.location:id,name',
                'conditionReport.equipmentItem:id,asset_tag,name',
                'maintenancePlan:id,name',
                'replacementEquipmentItem:id,asset_tag,name',
            ])
            ->latest('opened_at')
            ->latest('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        $reports = $issues->getCollection()
            ->pluck('conditionReport')
            ->filter(fn (?ConditionReport $report): bool => $report !== null)
            ->values();
        $serializedReports = collect($serializeConditionReports->handle($reports))->keyBy('id');

        return Inertia::render('issues/Index', [
            'issues' => $issues->through(fn (EquipmentIssue $issue): array => [
                'id' => $issue->id,
                'type' => $issue->type->value,
                'status' => $issue->status->value,
                'description' => $issue->description,
                'resolution_notes' => $issue->resolution_notes,
                'opened_at' => $issue->opened_at->toIso8601String(),
                'resolved_at' => $issue->resolved_at?->toIso8601String(),
                'scheduled_for' => $issue->scheduled_for?->toDateString(),
                'expected_back_on' => $issue->expected_back_on?->toDateString(),
                'vendor' => $issue->vendor,
                'cost_cents' => $seesWholeQueue ? $issue->cost_cents : null,
                'maintenance_plan' => $issue->maintenancePlan?->only(['id', 'name']),
                'assignees' => $issue->assignees->map(fn (User $user): array => $user->only(['id', 'name']))->values()->all(),
                'is_replaced' => $issue->is_replaced,
                'replacement_equipment_item' => $issue->replacementEquipmentItem?->only(['id', 'asset_tag', 'name']),
                'equipment_item' => [
                    ...$this->serializeEquipment($issue->equipmentItem),
                    'open_issues_count' => (int) $issue->equipmentItem->getAttribute('open_issues_count'),
                ],
                'reservation' => $issue->reservation !== null && ($seesWholeQueue || $issue->reservation->concerns($user))
                    ? $issue->reservation->only(['id', 'title'])
                    : null,
                'opened_by' => $issue->openedBy?->only(['id', 'name']),
                'resolved_by' => $issue->resolvedBy?->only(['id', 'name']),
                'condition_report' => $issue->condition_report_id === null ? null : $serializedReports->get($issue->condition_report_id),
            ]),
            'status' => $status,
            'type' => $type ?? IndexEquipmentIssueRequest::ALL,
            'assigned' => $request->onlyAssignedToMe() ? 'me' : null,
            'seesWholeQueue' => $seesWholeQueue,
            'members' => $seesWholeQueue
                ? AssignEquipmentIssue::assignableMembers($station)->map(fn (User $member): array => ['id' => $member->id, 'name' => $member->name])->values()
                : [],
            'types' => collect(EquipmentIssueType::cases())
                ->map(fn (EquipmentIssueType $type): array => ['value' => $type->value, 'label' => $type->label()])
                ->values(),
            'outOfService' => $seesWholeQueue ? $this->outOfServiceWithoutIssue($station) : [],
            'timezone' => $station->timezone,
            'currency' => $station->currency,
            'locations' => $seesWholeQueue ? $station->locations()->where('is_active', true)->orderBy('name')->get(['id', 'name']) : [],
            'conditions' => collect(EquipmentCondition::cases())
                ->map(fn (EquipmentCondition $condition): array => ['value' => $condition->value, 'label' => $condition->label()])
                ->values(),
            'lifecycleStatuses' => array_column(ResolveEquipmentIssue::OUTCOMES, 'value'),
            'canManage' => $user->can(EquipmentIssuePolicy::MANAGE)
                && $user->canInStation($station, StationCapability::ManageMaintenance),
        ]);
    }

    /**
     * Any member of the station reports a problem on one of its items; the equipment stays in service.
     */
    public function store(StoreEquipmentIssueRequest $request, EquipmentItem $equipmentItem, ReportEquipmentIssue $report): RedirectResponse
    {
        $issue = $report->handle($equipmentItem, $request->user(), $request->type(), $request->description());

        return $this->withSuccessToast(
            back(fallback: route('equipment.show', $equipmentItem)),
            $issue->wasRecentlyCreated
                ? 'Problème signalé. Les responsables de la station sont prévenus.'
                : 'Signalement ajouté à l’incident déjà ouvert pour ce matériel. Les responsables sont prévenus.',
        );
    }

    public function update(ResolveEquipmentIssueRequest $request, EquipmentIssue $equipmentIssue, ResolveEquipmentIssue $resolve): RedirectResponse
    {
        abort_unless($equipmentIssue->station_id === $this->currentStation($request)->id, 404);

        $issue = $resolve->handle($equipmentIssue, $request->user(), $request->payload());
        $staysOutOfService = $request->payload()['lifecycle_status'] === EquipmentLifecycleStatus::Active->value
            && $issue->equipmentItem->lifecycle_status !== EquipmentLifecycleStatus::Active;

        return $this->withSuccessToast(back(), $staysOutOfService
            ? 'Incident matériel résolu. Le matériel reste hors service : un autre ordre de travail est encore en cours.'
            : 'Incident matériel résolu.');
    }

    /**
     * Keep the work-order details of an open issue up to date (planning, vendor, cost so far, follow-up note).
     */
    public function updateDetails(UpdateEquipmentIssueDetailsRequest $request, EquipmentIssue $equipmentIssue, UpdateEquipmentIssueDetails $updateDetails): RedirectResponse
    {
        $issue = $updateDetails->handle($equipmentIssue, $request->user(), $request->payload());
        $affected = $issue->getRelation('affectedReservations')->count();

        return $this->withSuccessToast(
            back(fallback: route('issues.index')),
            'Suivi de l’incident mis à jour.'.match (true) {
                $affected === 0 => '',
                $affected === 1 => ' 1 réservation à venir perd ce matériel : ses responsables ont été prévenus.',
                default => " {$affected} réservations à venir perdent ce matériel : leurs responsables ont été prévenus.",
            },
        );
    }

    /**
     * Name the members responsible for an open issue.
     */
    public function assign(AssignEquipmentIssueRequest $request, EquipmentIssue $equipmentIssue, AssignEquipmentIssue $assign): RedirectResponse
    {
        $issue = $assign->handle($equipmentIssue, $request->user(), $request->assigneeIds());

        return $this->withSuccessToast(
            back(fallback: route('issues.index')),
            match (true) {
                $issue->type->isMaintenanceWork() && $issue->assignees->isEmpty() => 'Maintenance sans responsable.',
                $issue->type->isMaintenanceWork() => 'Responsables de la maintenance mis à jour.',
                $issue->assignees->isEmpty() => 'Incident sans responsable.',
                default => 'Responsables de l’incident mis à jour.',
            },
        );
    }

    /**
     * "Marquer comme fait": close a preventive work order whose equipment stayed in service.
     */
    public function complete(CompleteEquipmentIssueRequest $request, EquipmentIssue $equipmentIssue, CompletePreventiveMaintenance $complete): RedirectResponse
    {
        $complete->handle($equipmentIssue, $request->user(), $request->payload());

        return $this->withSuccessToast(back(fallback: route('maintenance.index')), 'Entretien marqué comme fait. Le plan est reprogrammé.');
    }

    /**
     * Equipment in maintenance or missing that no open issue explains: it can only be put back into service.
     *
     * @return list<array{id: string, asset_tag: string, name: string, condition: string, lifecycle_status: string, custody_status: string, current_location_id: int|null}>
     */
    private function outOfServiceWithoutIssue(Station $station): array
    {
        return array_values($station->equipmentItems()
            ->whereIn('lifecycle_status', [EquipmentLifecycleStatus::Maintenance, EquipmentLifecycleStatus::Missing])
            ->whereDoesntHave('issues', fn (Builder $query): Builder => $query->where('status', EquipmentIssueStatus::Open))
            ->orderBy('asset_tag')
            ->limit(self::OUT_OF_SERVICE_LIMIT)
            ->get(explode(',', self::EQUIPMENT_COLUMNS))
            ->map(fn (EquipmentItem $equipment): array => $this->serializeEquipment($equipment))
            ->all());
    }

    /**
     * @return array{id: string, asset_tag: string, name: string, condition: string, lifecycle_status: string, custody_status: string, current_location_id: int|null}
     */
    private function serializeEquipment(EquipmentItem $equipment): array
    {
        return [
            'id' => $equipment->id,
            'asset_tag' => $equipment->asset_tag,
            'name' => $equipment->name,
            'condition' => $equipment->condition->value,
            'lifecycle_status' => $equipment->lifecycle_status->value,
            'custody_status' => $equipment->custody_status->value,
            'current_location_id' => $equipment->current_location_id,
        ];
    }
}
