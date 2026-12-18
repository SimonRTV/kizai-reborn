<?php

namespace App\Http\Requests\Reservations;

use App\Enums\ReservationStatus;
use App\Enums\StationCapability;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/**
 * Planning filters. Unknown values fall back to their defaults instead of failing, as in the old app.
 *
 * Members only see the reservations that concern them, except in the calendar where they may open the
 * read-only station scope (`scope=all`): entries of other people are then anonymised by the controller.
 */
class IndexReservationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Reservation::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'view' => ['nullable', 'string'],
            'status' => ['nullable', 'string'],
            'scope' => ['nullable', 'string'],
            'attention' => ['nullable', 'string'],
            'responsible' => ['nullable', 'string'],
            'production' => ['nullable', 'string'],
            'month' => ['nullable', 'string'],
        ];
    }

    /**
     * @return array{view: 'calendar'|'list', status: ReservationStatus|null, scope: 'all'|'mine', attention: 'overdue'|'due_today'|'handover'|'inspection'|null, responsible: int|null, production: string|null, month: string}
     */
    public function filters(Station $station, User $user): array
    {
        $canManage = $user->canInStation($station, StationCapability::OperateDesk);
        $view = $this->string('view')->toString() === 'list' ? 'list' : 'calendar';
        $attention = match ($this->string('attention')->toString()) {
            'overdue' => 'overdue',
            'due_today' => 'due_today',
            'handover' => 'handover',
            'inspection' => 'inspection',
            default => null,
        };
        $responsible = $canManage ? (int) filter_var($this->input('responsible'), FILTER_VALIDATE_INT) : 0;
        $month = $this->string('month')->toString();
        $production = $this->string('production')->toString();
        $requestedScope = $this->string('scope')->toString();
        $scope = match (true) {
            $canManage => $requestedScope === 'mine' ? 'mine' : 'all',
            $view === 'calendar' && $requestedScope === 'all' => 'all',
            default => 'mine',
        };

        return [
            'view' => $view,
            'status' => ReservationStatus::tryFrom($this->string('status')->toString()),
            'scope' => $scope,
            'attention' => $attention,
            'responsible' => $responsible > 0 ? $responsible : null,
            'production' => Str::isUlid($production) ? $production : null,
            'month' => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1
                ? $month
                : now($station->timezone)->format('Y-m'),
        ];
    }
}
