<?php

namespace Tests\Feature;

use App\Actions\Notifications\ImportantEventNotifier;
use App\Models\EquipmentIssue;
use App\Models\EquipmentItem;
use App\Models\Location;
use App\Models\Station;
use App\Models\User;
use App\Notifications\InboxEmail;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class IssueNotificationTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private User $manager;

    private User $owner;

    private User $borrower;

    private User $member;

    private Location $location;

    private EquipmentItem $equipment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('media');
        Queue::fake();
        $this->setUpStationPermissions();

        $this->station = $this->createStation(['name' => 'Studio Nord']);
        $this->manager = $this->createStationMember($this->station, 'manager');
        $this->owner = $this->createStationMember($this->station, 'manager');
        $this->borrower = $this->createStationMember($this->station, 'member', canSelfService: true);
        $this->member = $this->createStationMember($this->station);
        $this->location = Location::factory()->for($this->station)->create();
        $this->equipment = EquipmentItem::factory()->for($this->station)->create([
            'asset_tag' => 'AUD-7',
            'current_location_id' => $this->location->id,
        ]);
    }

    public function test_opening_and_resolving_an_incident_notifies_the_responsible_people(): void
    {
        $this->owner->forceFill(['notification_preferences' => ['equipment' => true]])->save();

        $this->actingAs($this->manager)
            ->post(route('equipment.maintenance.store', $this->equipment), [
                'description' => 'Contrôle du connecteur audio nécessaire.',
            ])
            ->assertSessionHasNoErrors();

        $issue = EquipmentIssue::query()->sole();
        $opened = $this->notificationsFor($this->owner);

        $this->assertCount(1, $opened);
        $this->assertSame('workspace', $opened->sole()->type);
        $this->assertSame('equipment', $opened->sole()->data['category']);
        $this->assertSame('Nouvel incident matériel', $opened->sole()->data['title']);
        $this->assertSame('[Studio Nord] Maintenance démarrée pour AUD-7.', $opened->sole()->data['body']);
        $this->assertSame('/issues?status=open', $opened->sole()->data['action_path']);
        $this->assertSame('equipment_issue_opened', $opened->sole()->data['kind']);
        $this->assertSame($issue->id, $opened->sole()->data['issue_id']);
        $this->assertSame($this->station->id, $opened->sole()->data['station_id']);
        $this->assertCount(0, $this->notificationsFor($this->manager));
        $this->assertCount(0, $this->notificationsFor($this->member));
        $this->assertCount(0, $this->notificationsFor($this->borrower));
        Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job): bool => $job->notification instanceof InboxEmail
            && $job->notifiables->pluck('id')->all() === [$this->owner->id]);

        $this->actingAs($this->owner)
            ->patch(route('issues.update', $issue), [
                'condition' => 'good',
                'lifecycle_status' => 'active',
                'location_id' => $this->location->id,
                'resolution_notes' => 'Connecteur testé et remis en service.',
            ])
            ->assertSessionHasNoErrors();

        $resolved = $this->notificationsFor($this->manager);

        $this->assertCount(1, $resolved);
        $this->assertSame('equipment', $resolved->sole()->data['category']);
        $this->assertSame('Incident résolu', $resolved->sole()->data['title']);
        $this->assertSame('[Studio Nord] L’incident concernant AUD-7 a été résolu.', $resolved->sole()->data['body']);
        $this->assertSame('/equipment/'.$this->equipment->id, $resolved->sole()->data['action_path']);
        $this->assertSame('equipment_issue_resolved', $resolved->sole()->data['kind']);
        $this->assertCount(1, $this->notificationsFor($this->owner));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function issueTypeSentences(): array
    {
        return [
            'damage' => ['damage', 'Dommage signalé pour AUD-7.'],
            'missing' => ['missing', 'Matériel manquant signalé pour AUD-7.'],
            'maintenance' => ['maintenance', 'Maintenance démarrée pour AUD-7.'],
            'preventive' => ['preventive', 'Entretien préventif à effectuer pour AUD-7.'],
        ];
    }

    #[DataProvider('issueTypeSentences')]
    public function test_each_issue_type_is_announced_with_its_own_sentence(string $type, string $sentence): void
    {
        $issue = EquipmentIssue::factory()->create([
            'station_id' => $this->station->id,
            'equipment_item_id' => $this->equipment->id,
            'opened_by_id' => $this->manager->id,
            'type' => $type,
        ]);

        app(ImportantEventNotifier::class)->equipmentIssueOpened($issue, $this->manager);

        $notification = $this->notificationsFor($this->owner)->sole();
        $this->assertSame('Nouvel incident matériel', $notification->data['title']);
        $this->assertSame('[Studio Nord] '.$sentence, $notification->data['body']);
        $this->assertCount(0, $this->notificationsFor($this->manager));
    }

    /**
     * @return Collection<int, DatabaseNotification>
     */
    private function notificationsFor(User $user): Collection
    {
        return DatabaseNotification::query()
            ->where('notifiable_type', $user->getMorphClass())
            ->where('notifiable_id', $user->id)
            ->get()
            ->toBase();
    }
}
