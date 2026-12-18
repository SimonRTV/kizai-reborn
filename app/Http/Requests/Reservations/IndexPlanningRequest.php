<?php

namespace App\Http\Requests\Reservations;

use App\Actions\Reservations\BuildPlanningTimeline;
use App\Models\Reservation;
use App\Models\Station;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Station planning filters. Like the reservation list, unknown values fall back to their defaults instead of failing.
 */
class IndexPlanningRequest extends FormRequest
{
    /** The window of a first visit, around the weeks the timeline opens on. */
    private const DEFAULT_DAYS = 126;

    private const DEFAULT_PAST_DAYS = 28;

    public function authorize(): bool
    {
        return $this->user()?->can('viewAny', Reservation::class) ?? false;
    }

    /** @return array<string, ValidationRule|array<mixed>|string> */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'string'],
            'days' => ['nullable'],
            'group' => ['nullable', 'string'],
            'category' => ['nullable'],
            'location' => ['nullable'],
            'search' => ['nullable', 'string'],
            'maintenance' => ['nullable'],
            'page' => ['nullable'],
        ];
    }

    /**
     * The window starts on the requested day, or on Monday of the current week (station time). With no length
     * either, it also holds the weeks before that Monday.
     *
     * @param  list<string>  $groups  the groupings the viewer may use, preferred first
     * @return array{from: string, days: int, group: string, category: int|null, location: int|null, search: string|null, page: int, maintenance: bool}
     */
    public function filters(Station $station, User $user, array $groups): array
    {
        $from = $this->string('from')->toString();
        $parsedFrom = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1
            ? CarbonImmutable::createFromFormat('!Y-m-d', $from, $station->timezone)
            : null;
        $days = (int) filter_var($this->input('days'), FILTER_VALIDATE_INT);
        $group = $this->string('group')->toString();
        $category = (int) filter_var($this->input('category'), FILTER_VALIDATE_INT);
        $location = (int) filter_var($this->input('location'), FILTER_VALIDATE_INT);
        $search = trim($this->string('search')->toString());
        $page = (int) filter_var($this->input('page'), FILTER_VALIDATE_INT);

        return [
            'from' => $parsedFrom instanceof CarbonImmutable && $parsedFrom->format('Y-m-d') === $from
                ? $from
                : CarbonImmutable::now($station->timezone)->startOfWeek(CarbonInterface::MONDAY)->subDays($days > 0 ? 0 : self::DEFAULT_PAST_DAYS)->toDateString(),
            'days' => $days > 0 ? min($days, BuildPlanningTimeline::MAX_WINDOW_DAYS) : self::DEFAULT_DAYS,
            'group' => in_array($group, $groups, true) ? $group : ($groups[0] ?? BuildPlanningTimeline::GROUP_CATEGORY),
            'category' => $category > 0 ? $category : null,
            'location' => $location > 0 ? $location : null,
            'search' => $search === '' ? null : mb_substr($search, 0, 100),
            'page' => max(1, $page),
            'maintenance' => $this->boolean('maintenance'),
        ];
    }
}
