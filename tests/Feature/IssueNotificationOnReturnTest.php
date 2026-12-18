<?php

namespace Tests\Feature;

use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Location;
use App\Models\Reservation;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class IssueNotificationOnReturnTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        $this->setUpStationPermissions();
    }

    public function test_an_incident_discovered_during_a_return_notifies_station_managers_internally(): void
    {
        $station = $this->createStation(['name' => 'Studio Lausanne', 'self_return_requires_inspection' => false]);
        $manager = $this->createStationMember($station, 'manager');
        $owner = $this->createStationMember($station, 'manager');
        $borrower = $this->createStationMember($station, 'member', canSelfService: true);
        $member = $this->createStationMember($station);
        $location = Location::factory()->for($station)->create();
        $equipment = EquipmentItem::factory()->for($station)->create([
            'asset_tag' => 'AUD-404',
            'current_location_id' => $location->id,
            'custody_status' => 'checked_out',
        ]);
        $reservation = Reservation::factory()->for($station)->create([
            'requested_by_id' => $borrower->id,
            'responsible_user_id' => $borrower->id,
            'handoff_mode' => 'self_service',
            'status' => 'checked_out',
        ]);
        $reservationItem = $reservation->items()->create([
            'equipment_item_id' => $equipment->id,
            'status' => 'issued',
            'issued_at' => now(),
        ]);

        $this->actingAs($borrower)
            ->post(route('reservations.returns.store', $reservation), [
                'items' => [[
                    'reservation_item_id' => $reservationItem->id,
                    'condition' => 'damaged_usable',
                    'notes' => 'Le connecteur audio est desserré.',
                    'location_id' => $location->id,
                    'photos' => [UploadedFile::fake()->image('connecteur.jpg')],
                ]],
            ])
            ->assertSessionHasNoErrors();

        $issue = EquipmentIssue::query()->sole();

        foreach ([$manager, $owner] as $recipient) {
            $notification = $recipient->notifications()->sole();

            $this->assertSame('workspace', $notification->type);
            $this->assertSame('equipment', $notification->data['category']);
            $this->assertSame('Nouvel incident matériel', $notification->data['title']);
            $this->assertSame('[Studio Lausanne] Dommage signalé pour AUD-404.', $notification->data['body']);
            $this->assertSame('/issues?status=open', $notification->data['action_path']);
            $this->assertSame($station->id, $notification->data['station_id']);
            $this->assertSame('equipment_issue_opened', $notification->data['kind']);
            $this->assertSame($issue->id, $notification->data['issue_id']);
        }

        foreach ([$borrower, $member] as $nonRecipient) {
            /** @var User $nonRecipient */
            $this->assertSame(0, $nonRecipient->notifications()->count());
        }
    }
}
