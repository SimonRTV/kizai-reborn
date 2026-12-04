<?php

namespace Tests\Feature\Material;

use App\Actions\Reservations\ReservationConflictService;
use App\Models\EquipmentItem;
use App\Models\Reservation;
use App\Models\ReservationItem;
use App\Models\Station;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class ReservationConflictServiceTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private EquipmentItem $camera;

    private CarbonImmutable $day;

    protected function setUp(): void
    {
        parent::setUp();

        $this->station = $this->createStation();
        $this->camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-1', 'name' => 'Caméra']);
        $this->day = CarbonImmutable::now()->addDays(3)->startOfDay();
    }

    /**
     * @param  list<EquipmentItem>  $equipment
     * @param  array<string, mixed>  $attributes
     */
    private function reservation(int $startHour, int $endHour, array $equipment, string $status = 'approved', string $itemStatus = 'reserved', array $attributes = []): Reservation
    {
        $reservation = Reservation::factory()->for($this->station)->create([
            'status' => $status,
            'starts_at' => $this->day->setTime($startHour, 0),
            'ends_at' => $this->day->setTime($endHour, 0),
            ...$attributes,
        ]);

        foreach ($equipment as $item) {
            ReservationItem::factory()->for($reservation)->for($item, 'equipmentItem')->create(['status' => $itemStatus]);
        }

        return $reservation;
    }

    public function test_overlaps_are_half_open_so_touching_periods_do_not_conflict(): void
    {
        $existing = $this->reservation(10, 12, [$this->camera]);
        $service = app(ReservationConflictService::class);

        $this->assertCount(0, $service->find($this->station, [$this->camera->id], $this->day->setTime(12, 0), $this->day->setTime(14, 0)));
        $this->assertCount(0, $service->find($this->station, [$this->camera->id], $this->day->setTime(8, 0), $this->day->setTime(10, 0)));
        $overlapping = $service->find($this->station, [$this->camera->id], $this->day->setTime(11, 0), $this->day->setTime(13, 0));
        $this->assertSame([$existing->id], $overlapping->pluck('id')->all());
        $this->assertCount(0, $service->find($this->station, [$this->camera->id], $this->day->setTime(11, 0), $this->day->setTime(13, 0), $existing->id));
        $this->assertSame([$this->camera->id], $service->blockingEquipmentIdsForPeriod($this->station, [$this->camera->id], $this->day->setTime(9, 0), $this->day->setTime(11, 0))->all());
        $this->assertCount(0, $service->blockingEquipmentIdsForPeriod($this->station, [], $this->day->setTime(9, 0), $this->day->setTime(11, 0)));
    }

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function blockingCases(): array
    {
        return [
            'requested' => ['requested', 'reserved', true],
            'approved' => ['approved', 'reserved', true],
            'checked out and issued' => ['checked_out', 'issued', true],
            'return pending and reported' => ['return_pending', 'return_reported', true],
            'draft' => ['draft', 'reserved', false],
            'completed' => ['completed', 'returned', false],
            'rejected' => ['rejected', 'reserved', false],
            'cancelled' => ['cancelled', 'reserved', false],
            'checked out but not issued' => ['checked_out', 'not_issued', false],
            'return pending but returned' => ['return_pending', 'returned', false],
            'approved but missing' => ['approved', 'missing', false],
        ];
    }

    #[DataProvider('blockingCases')]
    public function test_only_blocking_reservations_and_items_conflict(string $status, string $itemStatus, bool $blocks): void
    {
        $this->reservation(10, 12, [$this->camera], $status, $itemStatus);

        $conflicts = app(ReservationConflictService::class)->find($this->station, [$this->camera->id], $this->day->setTime(9, 0), $this->day->setTime(11, 0));

        $this->assertSame($blocks ? 1 : 0, $conflicts->count());
    }

    public function test_overdue_custody_keeps_blocking_as_if_the_reservation_ended_now(): void
    {
        $lens = EquipmentItem::factory()->for($this->station)->create();
        $overdue = Reservation::factory()->for($this->station)->create([
            'status' => 'checked_out',
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDay(),
        ]);
        $overdue->items()->create(['equipment_item_id' => $this->camera->id, 'status' => 'issued']);
        $overdue->items()->create(['equipment_item_id' => $lens->id, 'status' => 'reserved']);
        $service = app(ReservationConflictService::class);
        $ids = [$this->camera->id, $lens->id];

        // A period starting now: the camera is still out, the lens line never left and its period is over.
        $blocking = $service->find($this->station, $ids, now(), now()->addHours(2));
        $this->assertSame([$overdue->id], $blocking->pluck('id')->all());
        $this->assertSame([$this->camera->id], $blocking->first()?->items->pluck('equipment_item_id')->all());
        $this->assertFalse($service->bookedPeriodOverlaps($overdue, now(), now()->addHours(2)));
        $this->assertSame([$this->camera->id], $service->blockingEquipmentIdsForPeriod($this->station, $ids, now()->subHour(), now()->addHour())->all());

        // "As if it ended now": a later period is not blocked, and neither is the excluded reservation itself.
        $this->assertCount(0, $service->find($this->station, $ids, now()->addHour(), now()->addHours(3)));
        $this->assertCount(0, $service->find($this->station, $ids, now(), now()->addHours(2), $overdue->id));

        // Once the return is accepted nothing blocks any more; a reported return still does.
        $overdue->items()->where('equipment_item_id', $this->camera->id)->update(['status' => 'return_reported']);
        $overdue->update(['status' => 'return_pending']);
        $this->assertCount(1, $service->find($this->station, $ids, now(), now()->addHours(2)));

        $overdue->items()->where('equipment_item_id', $this->camera->id)->update(['status' => 'returned']);
        $overdue->update(['status' => 'completed']);
        $this->assertCount(0, $service->find($this->station, $ids, now(), now()->addHours(2)));
    }

    public function test_equipment_picked_up_early_blocks_from_now_until_the_end_of_its_reservation(): void
    {
        $lens = EquipmentItem::factory()->for($this->station)->create();
        $early = $this->reservation(10, 12, [], 'checked_out');
        $early->items()->create(['equipment_item_id' => $this->camera->id, 'status' => 'issued']);
        $early->items()->create(['equipment_item_id' => $lens->id, 'status' => 'reserved']);
        $service = app(ReservationConflictService::class);
        $ids = [$this->camera->id, $lens->id];

        $beforeItStarts = $service->find($this->station, $ids, now()->addHour(), now()->addHours(3));
        $this->assertSame([$early->id], $beforeItStarts->pluck('id')->all());
        $this->assertSame([$this->camera->id], $beforeItStarts->first()?->items->pluck('equipment_item_id')->all());

        // Touching the end of the booked period stays free (half-open), a past period is untouched.
        $this->assertCount(0, $service->find($this->station, $ids, $this->day->setTime(12, 0), $this->day->setTime(14, 0)));
        $this->assertCount(0, $service->find($this->station, $ids, now()->subDays(2), now()->subDay()));
        $this->assertCount(2, $service->find($this->station, $ids, $this->day->setTime(11, 0), $this->day->setTime(13, 0))->first()?->items ?? []);
    }

    public function test_summaries_report_overdue_custody_for_single_and_batched_lookups(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $overdue = Reservation::factory()->for($this->station)->create([
            'status' => 'checked_out',
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDay(),
        ]);
        $overdue->items()->create(['equipment_item_id' => $this->camera->id, 'status' => 'issued']);
        $startingNow = Reservation::factory()->for($this->station)->create([
            'status' => 'requested',
            'starts_at' => now()->subMinutes(5),
            'ends_at' => now()->addHours(3),
        ]);
        $startingNow->items()->create(['equipment_item_id' => $this->camera->id]);
        $later = $this->reservation(10, 12, [$this->camera], 'requested');
        $service = app(ReservationConflictService::class);

        $single = $service->summariesFor($startingNow, $manager);
        $this->assertSame([$overdue->id], $single->pluck('id')->all());
        $this->assertCount(0, $service->summariesFor($later, $manager));

        $batched = $service->summariesForMany(
            $this->station,
            Reservation::query()->whereKey([$startingNow->id, $later->id])->with('items.equipmentItem')->get(),
            $manager,
        );
        $this->assertEquals($single->all(), $batched[$startingNow->id]);
        $this->assertSame([], $batched[$later->id]);
    }

    public function test_batched_summaries_match_single_summaries_with_one_conflict_query(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $lens = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'LEN-1', 'name' => 'Objectif']);
        $first = $this->reservation(10, 12, [$this->camera], 'requested');
        $second = $this->reservation(11, 13, [$this->camera, $lens], 'requested');
        $third = $this->reservation(14, 16, [$lens], 'requested');
        $this->reservation(15, 17, [$lens], 'approved');
        $this->reservation(9, 10, [$this->camera], 'approved');
        $this->reservation(12, 14, [$lens], 'approved');
        $service = app(ReservationConflictService::class);
        $pending = Reservation::query()->whereKey([$first->id, $second->id, $third->id])->with('items.equipmentItem')->get();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $batched = $service->summariesForMany($this->station, $pending, $manager);
        DB::disableQueryLog();

        $this->assertLessThanOrEqual(5, count(DB::getQueryLog()));
        foreach ([$first, $second, $third] as $reservation) {
            $this->assertEquals($service->summariesFor($reservation->fresh() ?? $reservation, $manager)->all(), $batched[$reservation->id]);
        }
        $this->assertCount(1, $batched[$first->id]);
        $this->assertCount(2, $batched[$second->id]);
        $this->assertCount(1, $batched[$third->id]);
    }

    public function test_other_stations_are_ignored(): void
    {
        $otherStation = $this->createStation();
        Reservation::factory()->for($otherStation)->create(['starts_at' => $this->day->setTime(10, 0), 'ends_at' => $this->day->setTime(12, 0), 'status' => 'approved'])
            ->items()->create(['equipment_item_id' => $this->camera->id, 'status' => 'reserved']);

        $this->assertCount(0, app(ReservationConflictService::class)->find($this->station, [$this->camera->id], $this->day->setTime(9, 0), $this->day->setTime(11, 0)));
    }

    public function test_summaries_hide_details_from_members_who_are_not_involved(): void
    {
        $manager = $this->createStationMember($this->station, 'manager');
        $requester = $this->createStationMember($this->station);
        $outsider = $this->createStationMember($this->station);
        $lens = EquipmentItem::factory()->for($this->station)->create();
        $mine = $this->reservation(10, 12, [$this->camera, $lens], 'requested', attributes: ['requested_by_id' => $outsider->id, 'responsible_user_id' => $outsider->id]);
        $theirs = $this->reservation(11, 13, [$this->camera], 'approved', attributes: ['requested_by_id' => $requester->id, 'responsible_user_id' => $requester->id]);
        $service = app(ReservationConflictService::class);

        $forOutsider = $service->summariesFor($mine, $outsider);
        $this->assertCount(1, $forOutsider);
        $this->assertSame($theirs->id, $forOutsider[0]['id']);
        $this->assertFalse($forOutsider[0]['can_view_details']);
        $this->assertSame('Réservé', $forOutsider[0]['title']);
        $this->assertNotSame($theirs->title, $forOutsider[0]['title']);
        $this->assertSame([['id' => $this->camera->id, 'asset_tag' => 'CAM-1', 'name' => 'Caméra']], $forOutsider[0]['equipment']);
        $this->assertSame(['id' => $requester->id, 'name' => $requester->name, 'email' => $requester->email], $forOutsider[0]['responsible_user']);

        $this->assertTrue($service->summariesFor($mine, $manager)[0]['can_view_details']);
        $this->assertSame($theirs->title, $service->summariesFor($mine, $manager)[0]['title']);
        $this->assertTrue($service->summariesFor($mine)[0]['can_view_details']);
        $this->assertTrue($service->summariesFor($theirs, $outsider)[0]['can_view_details']);

        $mine->update(['status' => 'cancelled']);
        $this->assertCount(0, $service->summariesFor($mine->fresh() ?? $mine, $manager));
    }

    public function test_pairs_for_station_list_each_overlapping_pair_once_with_shared_equipment(): void
    {
        $responsible = User::factory()->create(['name' => 'Paul']);
        $lens = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'LEN-1', 'name' => 'Objectif']);
        $first = $this->reservation(10, 12, [$this->camera, $lens], 'approved', attributes: ['responsible_user_id' => $responsible->id]);
        $second = $this->reservation(11, 13, [$this->camera], 'requested');
        $this->reservation(12, 14, [$lens], 'requested');
        $this->reservation(9, 15, [$this->camera], 'draft');

        $pairs = app(ReservationConflictService::class)->pairsForStation($this->station);

        $this->assertCount(1, $pairs);
        $pair = $pairs->first();
        $this->assertSame(['key', 'reservation', 'conflicting_reservation', 'equipment'], array_keys($pair));
        $this->assertSame("{$first->id}:{$second->id}", $pair['key']);
        $this->assertSame($first->id, $pair['reservation']['id']);
        $this->assertSame('approved', $pair['reservation']['status']);
        $this->assertSame('Paul', $pair['reservation']['responsible_user']['name']);
        $this->assertSame($second->id, $pair['conflicting_reservation']['id']);
        $this->assertSame([['id' => $this->camera->id, 'asset_tag' => 'CAM-1', 'name' => 'Caméra']], $pair['equipment']);
    }

    public function test_pairs_for_station_follow_real_custody_for_overdue_loans_and_early_pickups(): void
    {
        $lens = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'LEN-1', 'name' => 'Objectif']);
        $microphone = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'MIC-1', 'name' => 'Micro']);
        $overdue = Reservation::factory()->for($this->station)->create([
            'status' => 'checked_out',
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDay(),
        ]);
        $overdue->items()->create(['equipment_item_id' => $this->camera->id, 'status' => 'issued']);
        $overdue->items()->create(['equipment_item_id' => $lens->id, 'status' => 'reserved']);
        $inProgress = Reservation::factory()->for($this->station)->create([
            'status' => 'approved',
            'starts_at' => now()->subMinutes(5),
            'ends_at' => now()->addHours(3),
        ]);
        $inProgress->items()->create(['equipment_item_id' => $this->camera->id]);
        $inProgress->items()->create(['equipment_item_id' => $lens->id]);
        // An approved booking that was never collected and whose period is over competes with nothing.
        $expired = Reservation::factory()->for($this->station)->create([
            'status' => 'approved',
            'starts_at' => now()->subDays(2),
            'ends_at' => now()->subHours(2),
        ]);
        $expired->items()->create(['equipment_item_id' => $this->camera->id]);
        // "As if it ended now": a later booking of the overdue camera is not in conflict yet.
        $later = $this->reservation(14, 16, [$this->camera], 'approved');
        $pickedUpEarly = $this->reservation(10, 12, [], 'checked_out');
        $pickedUpEarly->items()->create(['equipment_item_id' => $microphone->id, 'status' => 'issued']);
        $beforeThePickup = Reservation::factory()->for($this->station)->create([
            'status' => 'requested',
            'starts_at' => now()->addHour(),
            'ends_at' => now()->addHours(2),
        ]);
        $beforeThePickup->items()->create(['equipment_item_id' => $microphone->id]);

        $pairs = app(ReservationConflictService::class)->pairsForStation($this->station)->keyBy('key');

        // The lens line of the overdue loan never left: only the camera that is still out is disputed.
        $this->assertEqualsCanonicalizing(
            ["{$overdue->id}:{$inProgress->id}", "{$beforeThePickup->id}:{$pickedUpEarly->id}"],
            $pairs->keys()->all(),
        );
        $this->assertSame(['CAM-1'], array_column($pairs["{$overdue->id}:{$inProgress->id}"]['equipment'], 'asset_tag'));
        $this->assertSame(['MIC-1'], array_column($pairs["{$beforeThePickup->id}:{$pickedUpEarly->id}"]['equipment'], 'asset_tag'));
        $this->assertFalse($pairs->keys()->contains(fn (string $key): bool => str_contains($key, $later->id) || str_contains($key, $expired->id)));

        // Once the camera is back the overdue loan no longer disputes anything.
        $overdue->items()->where('equipment_item_id', $this->camera->id)->update(['status' => 'returned']);
        $overdue->update(['status' => 'completed']);
        $this->assertSame(
            ["{$beforeThePickup->id}:{$pickedUpEarly->id}"],
            app(ReservationConflictService::class)->pairsForStation($this->station)->pluck('key')->all(),
        );
    }
}
