<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Source guards for the places where the material features meet: reservation lines, production vans,
 * the activity log labels and the upgrade checklist.
 */
class MaterialIntegrationSourceTest extends TestCase
{
    public function test_reservation_tabs_keep_form_inputs_mounted_and_preserve_the_scan_destination(): void
    {
        $page = $this->read('resources/js/pages/reservations/Show.vue');
        $scan = $this->read('resources/js/pages/checkouts/Scan.vue');
        $return = $this->read('resources/js/components/reservations/ReservationReturnPanel.vue');

        $this->assertStringContainsString(':unmount-on-hide="false"', $page);
        $this->assertStringContainsString("useEventListener('hashchange', openLinkedTab)", $page);
        $this->assertStringContainsString("'#return-report'", $scan);
        $this->assertStringContainsString('id="return-report"', $return);
        $this->assertMatchesRegularExpression('/<TabsContent\s+v-if="showsReturn"\s+value="return-report">\s*<ReservationReturnPanel/', $page);
        $this->assertStringContainsString(':initial-equipment-id="returnEquipmentId"', $page);
        $this->assertMatchesRegularExpression('/<MobileQrScanner\s+v-if="active"/', $return);
    }

    public function test_issued_reservation_lines_offer_to_report_a_problem_to_members_allowed_to(): void
    {
        $page = $this->read('resources/js/pages/reservations/Show.vue');

        foreach ([
            "import ReportIssueDialog from '@/components/issues/ReportIssueDialog.vue';",
            'page.props.auth.can.reportIssues',
            '<ReportIssueDialog',
            ':equipment-item="item.equipment_item"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $page);
        }
        $this->assertMatchesRegularExpression("/<ReportIssueDialog\\s+v-if=\"\\s*canReportIssues &&\\s+item\\.status === 'issued'\\s*\"/", $page);

        // The dialog sits next to the line link, not inside it (a button inside a link would navigate away).
        $line = substr($page, (int) strpos($page, 'v-for="item in reservation.items"'));
        $this->assertGreaterThan(strpos($line, '</Link>'), strpos($line, '<ReportIssueDialog'));
    }

    public function test_vans_link_to_their_page_only_for_members_who_may_see_vehicles(): void
    {
        $reservation = $this->read('resources/js/pages/reservations/Show.vue');
        $production = $this->read('resources/js/pages/productions/Show.vue');

        foreach ([$reservation, $production] as $page) {
            $this->assertStringContainsString("import { show as vehicleShow } from '@/actions/App/Http/Controllers/VehicleController';", $page);
        }

        $this->assertStringContainsString('v-if="permissions.viewVehicle"', $reservation);
        $this->assertStringContainsString(':href="vehicleShow(reservation.vehicle.id)"', $reservation);
        $this->assertStringContainsString('auth.can.viewVehicles', $production);
        $this->assertStringContainsString(":is=\"canViewVehicles ? Link : 'p'\"", $production);
        $this->assertStringContainsString('{ href: vehicleShow(vehicle.id) }', $production);
    }

    public function test_the_activity_log_names_every_resource_and_event_in_french(): void
    {
        $page = $this->read('resources/js/pages/activity/Index.vue');

        $this->assertStringContainsString("stations: 'Stations',", $page);

        foreach ([
            'created', 'updated', 'deleted', 'disabled', 'enabled', 'invitation_sent', 'password_reset_sent',
            'password_reset', 'password_changed', 'security_reset', 'manager_assigned', 'station_manager_assigned',
            'archived', 'restored',
        ] as $event) {
            $this->assertMatchesRegularExpression("/\n    {$event}: '[^']+',/", $page, "No French label for the {$event} activity event.");
        }
    }

    public function test_the_production_checklist_names_the_upgrade_commands_and_the_maintenance_schedule(): void
    {
        $readme = $this->read('README.md');
        $checklist = substr($readme, (int) strpos($readme, '## Production checklist'));

        foreach (['php artisan migrate', 'php artisan permissions:sync', 'including each upgrade', 'maintenance:open-due'] as $needle) {
            $this->assertStringContainsString($needle, $checklist);
        }
    }

    private function read(string $path): string
    {
        $source = file_get_contents(dirname(__DIR__, 2).'/'.$path);

        $this->assertIsString($source, "{$path} could not be read.");

        return $source;
    }
}
