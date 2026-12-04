<?php

namespace Tests\Unit;

use App\Enums\ConditionReportPhase;
use App\Enums\EquipmentCondition;
use App\Enums\EquipmentCustodyStatus;
use App\Enums\EquipmentIssueStatus;
use App\Enums\EquipmentIssueType;
use App\Enums\EquipmentLifecycleStatus;
use App\Enums\HandoffMode;
use App\Enums\InventoryAuditResult;
use App\Enums\InventoryAuditStatus;
use App\Enums\LedgerEventType;
use App\Enums\LocationType;
use App\Enums\MembershipRole;
use App\Enums\ProductionStatus;
use App\Enums\ReservationItemStatus;
use App\Enums\ReservationStatus;
use BackedEnum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionEnum;

class StatusBadgeLabelsTest extends TestCase
{
    /**
     * @return array<string, array{class-string<BackedEnum>}>
     */
    public static function enumProvider(): array
    {
        return [
            'MembershipRole' => [MembershipRole::class],
            'LocationType' => [LocationType::class],
            'EquipmentCondition' => [EquipmentCondition::class],
            'EquipmentLifecycleStatus' => [EquipmentLifecycleStatus::class],
            'EquipmentCustodyStatus' => [EquipmentCustodyStatus::class],
            'ReservationStatus' => [ReservationStatus::class],
            'ReservationItemStatus' => [ReservationItemStatus::class],
            'HandoffMode' => [HandoffMode::class],
            'ConditionReportPhase' => [ConditionReportPhase::class],
            'LedgerEventType' => [LedgerEventType::class],
            'EquipmentIssueStatus' => [EquipmentIssueStatus::class],
            'EquipmentIssueType' => [EquipmentIssueType::class],
            'InventoryAuditStatus' => [InventoryAuditStatus::class],
            'InventoryAuditResult' => [InventoryAuditResult::class],
            'ProductionStatus' => [ProductionStatus::class],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function badgeLabels(): array
    {
        $component = file_get_contents(
            dirname(__DIR__, 2).'/resources/js/components/material/StatusBadge.vue',
        );

        $this->assertIsString($component);
        $this->assertSame(
            1,
            preg_match('/const labels: Record<string, string> = \{(.*?)\n\};/s', $component, $block),
            'StatusBadge must declare its label map as `const labels: Record<string, string> = {...};`.',
        );

        preg_match_all(
            "/^\s*(?:'([^']+)'|([A-Za-z_][\w]*)):\s*(?:'((?:[^'\\\\]|\\\\.)*)'|\"([^\"]*)\"),?\s*$/m",
            $block[1],
            $entries,
            PREG_SET_ORDER,
        );

        $labels = [];

        foreach ($entries as $entry) {
            $key = $entry[1] !== '' ? $entry[1] : $entry[2];
            $labels[$key] = ($entry[4] ?? '') !== '' ? $entry[4] : stripslashes($entry[3]);
        }

        $this->assertNotEmpty($labels);

        return $labels;
    }

    /**
     * @param  class-string<BackedEnum>  $enumClass
     */
    #[DataProvider('enumProvider')]
    public function test_status_badge_labels_every_enum_value_like_its_php_label(string $enumClass): void
    {
        $this->assertTrue(enum_exists($enumClass), "{$enumClass} does not exist yet.");

        $enum = new ReflectionEnum($enumClass);

        $this->assertTrue($enum->isBacked(), "{$enumClass} must be string-backed.");
        $this->assertTrue($enum->hasMethod('label'), "{$enumClass} must expose label().");

        $labels = $this->badgeLabels();

        foreach ($enumClass::cases() as $case) {
            $this->assertArrayHasKey(
                (string) $case->value,
                $labels,
                "StatusBadge has no label for {$enumClass}::{$case->name} ('{$case->value}').",
            );
            $this->assertSame(
                $case->label(),
                $labels[(string) $case->value],
                "StatusBadge label for '{$case->value}' differs from {$enumClass}::{$case->name}->label().",
            );
        }
    }

    public function test_status_badge_falls_back_to_unknown(): void
    {
        $component = file_get_contents(
            dirname(__DIR__, 2).'/resources/js/components/material/StatusBadge.vue',
        );

        $this->assertIsString($component);
        $this->assertStringContainsString("props.status ?? props.value ?? 'unknown'", $component);
        $this->assertSame('Inconnu', $this->badgeLabels()['unknown'] ?? null);
    }
}
