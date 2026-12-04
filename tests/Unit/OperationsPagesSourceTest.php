<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Source guards for the operations screens: issues, maintenance dialogs and inventory audits.
 */
class OperationsPagesSourceTest extends TestCase
{
    public function test_the_issues_page_paginates_filters_by_type_and_shows_maintenance_details(): void
    {
        $page = $this->read('pages/issues/Index.vue');

        foreach ([
            'issues: Pagination<IssueCard>',
            'v-for="issue in issues.data"',
            'aria-label="Pagination des incidents"',
            'aria-label="Filtrer les incidents par type"',
            'Tous les types',
            'issue.expected_back_on',
            'issue.vendor',
            'formatCost(issue.cost_cents)',
            'issue.resolved_by',
            '<IssueResolutionForm',
        ] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }
    }

    public function test_out_of_service_equipment_can_be_put_back_into_service_from_the_issues_page(): void
    {
        $page = $this->read('pages/issues/Index.vue');
        $dialog = $this->read('components/issues/ReturnToServiceDialog.vue');

        $this->assertStringContainsString('v-for="equipment in outOfService"', $page);
        $this->assertSame(3, substr_count($page, '<ReturnToServiceDialog'));
        $this->assertStringContainsString('issue.equipment_item.open_issues_count > 1', $page);
        $this->assertStringContainsString('la remise en service les résout tous', $page);
        $this->assertStringContainsString('v-if="canManage"', $page);

        foreach ([
            'EquipmentServiceController.form(equipmentItem)',
            'Remettre en service',
            'name="condition"',
            'name="location_id"',
            'name="notes"',
            "['maintenance', 'missing'].includes(equipmentItem.lifecycle_status)",
        ] as $needle) {
            $this->assertStringContainsString($needle, $dialog);
        }
    }

    public function test_the_resolution_form_defaults_to_a_usable_item_back_in_service(): void
    {
        $form = $this->read('components/issues/IssueResolutionForm.vue');

        foreach ([
            'useForm(',
            'EquipmentIssueController.update(props.issue)',
            "const outOfServiceConditions = ['missing', 'unusable'];",
            "props.lifecycleStatuses.includes('active')",
            'props.issue.equipment_item.current_location_id',
            'Remettre en service',
            'Retirer du service',
        ] as $needle) {
            $this->assertStringContainsString($needle, $form);
        }

        $this->assertStringNotContainsString('<Form', $form);
    }

    public function test_the_maintenance_dialog_collects_the_planning_and_warns_about_upcoming_reservations(): void
    {
        $dialog = $this->read('components/issues/StartMaintenanceDialog.vue');

        foreach ([
            'name="expected_back_on"',
            'name="vendor"',
            'name="issue_id"',
            'v-if="issueId !== null"',
            'EquipmentMaintenanceImpactController.url(props.equipmentItem)',
            'v-for="reservation in impactedReservations"',
            'indisponible à la réservation et à la sortie.',
        ] as $needle) {
            $this->assertStringContainsString($needle, $dialog);
        }

        $this->assertStringNotContainsString('checkout', $dialog);
    }

    public function test_an_inventory_in_progress_scans_in_a_row_and_can_be_cancelled(): void
    {
        $page = $this->read('pages/inventory-audits/Show.vue');

        foreach ([
            'InventoryAuditController.cancel.form(audit)',
            'Annuler cet inventaire ?',
            'v-if="isCancelled"',
            'reactivated_asset_tags',
            'remis en service',
            ':feedback="scanFeedback"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }

        $this->assertMatchesRegularExpression('/<MobileQrScanner\s+continuous\b/', $page);
        $this->assertStringContainsString('Annulé sans rapprochement', $this->read('pages/inventory-audits/Index.vue'));
    }

    private function read(string $path): string
    {
        $source = file_get_contents(dirname(__DIR__, 2).'/resources/js/'.$path);

        $this->assertIsString($source, "{$path} could not be read.");

        return $source;
    }
}
