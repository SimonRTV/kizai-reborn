<?php

namespace Tests\Feature\Material;

use App\Actions\Equipment\EquipmentScanResolver;
use App\Models\EquipmentItem;
use App\Models\Kit;
use App\Models\Station;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\InteractsWithStations;
use Tests\TestCase;

class EquipmentScanResolverTest extends TestCase
{
    use InteractsWithStations, LazilyRefreshDatabase;

    private Station $station;

    private EquipmentItem $camera;

    protected function setUp(): void
    {
        parent::setUp();

        $this->station = $this->createStation();
        $this->camera = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'CAM-001', 'name' => 'Caméra cinéma']);
    }

    public function test_it_resolves_a_scanned_equipment_url(): void
    {
        $result = app(EquipmentScanResolver::class)->resolve($this->station, "  https://kizai.test/scan/equipment/{$this->camera->id}/  ");

        $this->assertSame('equipment', $result['type']);
        $this->assertSame('CAM-001 · Caméra cinéma', $result['label']);
        $this->assertSame([$this->camera->id], $result['equipment']->pluck('id')->all());
    }

    public function test_it_resolves_an_uppercase_ulid_in_the_url(): void
    {
        $result = app(EquipmentScanResolver::class)->resolve($this->station, '/scan/equipment/'.strtoupper($this->camera->id));

        $this->assertSame([$this->camera->id], $result['equipment']->pluck('id')->all());
    }

    public function test_it_resolves_a_raw_ulid(): void
    {
        $result = app(EquipmentScanResolver::class)->resolve($this->station, $this->camera->id);

        $this->assertSame('equipment', $result['type']);
        $this->assertSame([$this->camera->id], $result['equipment']->pluck('id')->all());
    }

    public function test_it_resolves_an_asset_tag(): void
    {
        $result = app(EquipmentScanResolver::class)->resolve($this->station, 'CAM-001');

        $this->assertSame('equipment', $result['type']);
        $this->assertSame([$this->camera->id], $result['equipment']->pluck('id')->all());
    }

    public function test_it_resolves_a_typed_asset_tag_regardless_of_case_preferring_the_exact_spelling(): void
    {
        $kit = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-01']);
        $kit->equipmentItems()->attach($this->camera->id);
        $resolver = app(EquipmentScanResolver::class);

        $this->assertSame([$this->camera->id], $resolver->resolve($this->station, ' cam-001 ')['equipment']->pluck('id')->all());
        $this->assertSame('kit', $resolver->resolve($this->station, 'kit-01')['type']);

        // A legacy item differing only by case is still reachable by its exact spelling.
        $legacy = EquipmentItem::factory()->for($this->station)->create(['asset_tag' => 'cam-001']);
        $this->assertSame([$legacy->id], $resolver->resolve($this->station, 'cam-001')['equipment']->pluck('id')->all());
        $this->assertSame([$this->camera->id], $resolver->resolve($this->station, 'CAM-001')['equipment']->pluck('id')->all());
    }

    public function test_it_resolves_a_kit_url_and_a_kit_asset_tag_to_the_kit_contents(): void
    {
        $lens = EquipmentItem::factory()->for($this->station)->create();
        $kit = Kit::factory()->for($this->station)->create(['asset_tag' => 'KIT-01', 'name' => 'Kit ENG']);
        $kit->equipmentItems()->attach([$this->camera->id, $lens->id]);
        $resolver = app(EquipmentScanResolver::class);

        foreach (["https://kizai.test/scan/kits/{$kit->id}", 'KIT-01'] as $code) {
            $result = $resolver->resolve($this->station, $code);

            $this->assertSame('kit', $result['type']);
            $this->assertSame('KIT-01 · Kit ENG', $result['label']);
            $this->assertEqualsCanonicalizing([$this->camera->id, $lens->id], $result['equipment']->pluck('id')->all());
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unknownCodes(): array
    {
        return [
            'foreign equipment url' => ['foreign-equipment-url'],
            'foreign asset tag' => ['FOREIGN-1'],
            'archived kit' => ['archived-kit'],
            'unknown code' => ['NOPE'],
            'raw ulid' => ['raw-ulid'],
        ];
    }

    #[DataProvider('unknownCodes')]
    public function test_codes_outside_the_station_fail_validation_on_the_code_key(string $case): void
    {
        $foreign = EquipmentItem::factory()->for($this->createStation())->create(['asset_tag' => 'FOREIGN-1']);
        $archivedKit = Kit::factory()->for($this->station)->create(['archived_at' => now()]);
        $code = match ($case) {
            'foreign-equipment-url' => "https://kizai.test/scan/equipment/{$foreign->id}",
            'archived-kit' => "https://kizai.test/scan/kits/{$archivedKit->id}",
            'raw-ulid' => $foreign->id,
            default => $case,
        };

        try {
            app(EquipmentScanResolver::class)->resolve($this->station, $code);
            $this->fail('An unknown code must throw a validation exception.');
        } catch (ValidationException $exception) {
            $this->assertSame(["Le code « {$code} » ne correspond à aucun matériel ou kit actif de cette station."], $exception->errors()['code']);
        }
    }
}
