<?php

namespace Tests\Unit;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

/**
 * Source guards for the material form controls.
 *
 * A native `<select>`/`<textarea>` bound with a one-way `:value` inside an Inertia `<Form>` slot is reset by Vue
 * on every slot re-render, which silently reverts what the user chose. The material pages therefore go through
 * `NativeSelect` and the `Textarea` UI component, which keep the value in state.
 */
class MaterialFormControlsTest extends TestCase
{
    /**
     * @var list<string>
     */
    private const CONVERTED_DIRECTORIES = [
        'pages/equipment',
        'pages/kits',
        'pages/reservations',
        'pages/checkouts',
        'pages/ledger',
        'pages/qr-labels',
        'components/equipment',
        'components/kits',
        'components/reservations',
        'components/checkouts',
        'components/scanning',
        'components/condition-reports',
        'components/ledger',
        'components/material',
    ];

    public function test_material_pages_never_render_raw_selects_or_textareas(): void
    {
        $offenders = [];
        $scannedFiles = 0;

        foreach ($this->vueFiles() as $path) {
            $scannedFiles++;

            if (preg_match('/<(select|textarea)\b/', $this->read($path)) === 1) {
                $offenders[] = str_replace($this->resourcePath(''), '', $path);
            }
        }

        $this->assertGreaterThan(25, $scannedFiles, 'The material source scan found too few files.');
        $this->assertSame([], $offenders, 'Use NativeSelect / Textarea instead of raw <select> / <textarea>.');
    }

    public function test_native_select_keeps_its_selection_in_state_and_stays_readable_on_phones(): void
    {
        $component = $this->source('components/ui/native-select/NativeSelect.vue');
        $index = $this->source('components/ui/native-select/index.ts');

        $this->assertStringContainsString('export { default as NativeSelect } from "./NativeSelect.vue"', $index);
        $this->assertStringContainsString('v-model="modelValue"', $component);
        $this->assertStringContainsString('defaultValue?:', $component);
        $this->assertStringContainsString('modelValue?:', $component);
        $this->assertStringContainsString('emits("update:modelValue"', $component);
        $this->assertStringContainsString('<slot />', $component);
        $template = substr($component, (int) strpos($component, '<template>'));
        $this->assertMatchesRegularExpression('/<select\b/', $template);
        $this->assertDoesNotMatchRegularExpression('/<select[^>]*\s:value=/', $template);
        $this->assertDoesNotMatchRegularExpression('/inheritAttrs:\s*false/', $component, 'name, id, required, disabled and ARIA attributes must fall through to the <select>.');
        // 16px on phones: iOS Safari zooms the page when a smaller form control is focused.
        $this->assertMatchesRegularExpression('/\btext-base\b[^\'"]*\bmd:text-sm\b/', $component);
        // The admin workspace styles `select:not([data-slot])`: the wrapper must keep that shared look.
        $this->assertStringNotContainsString('data-slot', $component);
        $this->assertStringContainsString('form?.addEventListener("reset", syncAfterFormReset)', $component);
    }

    public function test_condition_select_is_built_on_native_select_and_supports_v_model(): void
    {
        $component = $this->source('components/checkouts/ConditionSelect.vue');

        $this->assertStringContainsString("import { NativeSelect } from '@/components/ui/native-select';", $component);
        $this->assertStringContainsString(':model-value="modelValue"', $component);
        $this->assertStringContainsString(':default-value="defaultValue"', $component);
        $this->assertStringContainsString("'update:modelValue'", $component);
        $this->assertStringContainsString(':disabled="disabled"', $component);
    }

    public function test_reservation_form_keeps_typed_details_and_does_not_submit_from_the_search_box(): void
    {
        $form = $this->source('pages/reservations/Form.vue');

        $this->assertMatchesRegularExpression('/<Textarea\s+(?=[^>]*name="purpose")(?=[^>]*:default-value="sourceReservation\?\.purpose")[^>]*\/>/', $form);
        $this->assertMatchesRegularExpression('/<Input\s+(?=[^>]*v-model="search")(?=[^>]*@keydown\.enter\.prevent="loadAvailability")[^>]*\/>/s', $form);

        foreach (['selectedResponsibleUserId', 'selectedHandoffMode', 'categoryId', 'locationId'] as $model) {
            $this->assertMatchesRegularExpression('/<NativeSelect\s+(?=[^>]*v-model="'.$model.'")[^>]*>/', $form);
        }

        foreach (['responsible_user_id', 'handoff_mode', 'conflict_override_reason'] as $field) {
            $this->assertMatchesRegularExpression('/<Label\s+for="'.$field.'"/', $form);
            $this->assertStringContainsString('id="'.$field.'"', $form);
        }

        $this->assertStringContainsString(':aria-pressed="selectedKits.has(kit.id)"', $form);
        $this->assertStringContainsString(':selected-ids="selectedEquipmentIds"', $form);

        $picker = $this->source('components/reservations/EquipmentTypePicker.vue');

        $this->assertStringContainsString(':aria-pressed="selectedIds.has(item.id)"', $picker);
        $this->assertStringContainsString(':aria-label="`Ajouter un ${title(group)}`"', $picker);
        $this->assertStringContainsString(':aria-label="`Retirer un ${title(group)}`"', $picker);
        $this->assertStringContainsString('v-for="item in group.unavailable_items"', $picker);
        $this->assertStringContainsString('v-for="entry in unavailableReasons(group)"', $picker);
        $this->assertStringContainsString('Indisponible · {{ item.reason }}', $picker);
        $this->assertSame(2, substr_count($picker, '<BlockingReservationsPopover'));
        $this->assertStringContainsString('<BlockingReservationsPopover', $form);
        $this->assertStringContainsString(':timezone="timezone"', $form);

        // The popover sits in the booking form: its trigger must not submit it, and its link must not leave it.
        $popover = $this->source('components/reservations/BlockingReservationsPopover.vue');

        $this->assertMatchesRegularExpression('/<PopoverTrigger as-child>\s*<button\s+type="button"/', $popover);
        $this->assertMatchesRegularExpression('/v-if="reservation\.can_view_details"\s+:href="show\(reservation\.id\)\.url"\s+target="_blank"/', $popover);
        $this->assertStringContainsString('v-if="reservation.responsible_user.email"', $popover);
        $this->assertMatchesRegularExpression('/<div\s+v-if="group\.available_count"\s+class="[^"]*"\s+role="group"\s+:aria-label="`Quantité/', $picker);
    }

    public function test_reservation_form_refuses_a_period_that_ends_before_it_starts(): void
    {
        $form = $this->source('pages/reservations/Form.vue');

        $this->assertMatchesRegularExpression('/const periodIsInvalid = computed\(\s*\(\) => !!startsAt\.value && !!endsAt\.value && endsAt\.value <= startsAt\.value,\s*\);/', $form);
        $this->assertStringContainsString('if (!startsAt.value || !endsAt.value || periodIsInvalid.value) {', $form);
        $this->assertMatchesRegularExpression('/<Input\s+(?=[^>]*name="ends_at")(?=[^>]*:min="startsAt \|\| undefined")(?=[^>]*:aria-invalid="periodIsInvalid \|\| undefined")[^>]*\/>/s', $form);
        $this->assertMatchesRegularExpression("/periodIsInvalid\s+\? 'La fin doit être postérieure au début\.'\s+: errors\.ends_at/", $form);
        $this->assertSame(2, preg_match_all('/:disabled="\s*processing \|\| !selectedCount \|\| periodIsInvalid\s*"/', $form));
    }

    public function test_reservation_form_can_keep_a_draft_and_never_prefills_the_conflict_override_reason(): void
    {
        $form = $this->source('pages/reservations/Form.vue');

        $this->assertStringContainsString("props.reservation?.status === 'draft'", $form);
        $this->assertStringContainsString('v-if="!reservation || isDraft"', $form);
        $this->assertStringContainsString('Enregistrer le brouillon', $form);
        $this->assertStringContainsString("'Soumettre la demande'", $form);
        $this->assertMatchesRegularExpression('/name="submit"\s+value="1"/', $form);
        $this->assertMatchesRegularExpression('/name="submit"\s+value="0"/', $form);

        preg_match('/<Input\s+(?=[^>]*name="conflict_override_reason")[^>]*\/>/s', $form, $overrideInput);
        $this->assertNotEmpty($overrideInput, 'The override reason input must exist.');
        $this->assertStringNotContainsString('default-value', $overrideInput[0]);
        $this->assertStringNotContainsString('v-model', $overrideInput[0]);
        $this->assertStringContainsString('id="conflict_override_previous"', $form);
        $this->assertStringContainsString('v-if="reservation?.conflict_override_reason"', $form);
    }

    public function test_custody_panels_hold_every_line_choice_in_state(): void
    {
        $handover = $this->source('components/reservations/ReservationHandoverPanel.vue');
        $return = $this->source('components/reservations/ReservationReturnPanel.vue');
        $inspection = $this->source('components/reservations/ReservationInspectionPanel.vue');

        foreach ([$handover, $return, $inspection] as $panel) {
            $this->assertStringContainsString('v-model="conditions[item.id]"', $panel);
            $this->assertStringContainsString('const conditions = reactive<Record<number, EquipmentCondition>>({});', $panel);
            $this->assertStringContainsString('{ immediate: true }', $panel);
            $this->assertDoesNotMatchRegularExpression('/:default-value="item\.equipment_item\.condition"/', $panel);
        }

        $this->assertStringContainsString('v-model="returnLocations[item.id]"', $return);
        $this->assertStringContainsString("item.equipment_item.current_location_id ?? ''", $return);
        $this->assertStringContainsString('v-model="storageLocations[item.id]"', $inspection);
        $this->assertStringContainsString('v-model="dispositions[item.id]"', $inspection);
        // The inspection location has no default on purpose: the manager confirms where the item is stored.
        $this->assertStringContainsString("storageLocations[item.id] = '';", $inspection);
    }

    public function test_qr_checkout_keeps_the_borrower_and_conditions_after_a_failed_submit(): void
    {
        $page = $this->source('pages/checkouts/Create.vue');

        $this->assertStringContainsString('const responsibleUserId = ref(props.defaults.responsible_user_id);', $page);
        $this->assertMatchesRegularExpression('/<NativeSelect\s+(?=[^>]*v-model="responsibleUserId")(?=[^>]*name="responsible_user_id")[^>]*>/', $page);
        $this->assertStringContainsString('const conditions = reactive<Record<string, EquipmentCondition>>({});', $page);
        $this->assertStringContainsString('v-model="conditions[item.id]"', $page);
    }

    public function test_kit_dialog_keeps_location_and_description_while_picking_items(): void
    {
        $dialog = $this->source('components/kits/KitFormDialog.vue');

        $this->assertMatchesRegularExpression('/<NativeSelect\s+(?=[^>]*v-model="homeLocationId")(?=[^>]*name="home_location_id")[^>]*>/', $dialog);
        $this->assertMatchesRegularExpression('/<Textarea\s+(?=[^>]*v-model="description")(?=[^>]*name="description")[^>]*\/>/', $dialog);
        // Every opening starts from the stored kit, never from an abandoned edit.
        $this->assertMatchesRegularExpression(
            '/watch\(open, \(isOpen\) => \{\s*if \(isOpen\) \{[^}]*homeLocationId\.value = props\.kit\?\.home_location_id \?\? \'\';[^}]*description\.value = props\.kit\?\.description \?\? \'\';/s',
            $dialog,
        );
    }

    public function test_equipment_form_and_ledger_filters_keep_their_values_after_a_failed_submit(): void
    {
        $form = $this->source('pages/equipment/Form.vue');

        foreach (['equipment_category_id', 'current_location_id', 'condition'] as $field) {
            $this->assertMatchesRegularExpression('/<NativeSelect\s+(?=[^>]*name="'.$field.'")(?=[^>]*:default-value=)[^>]*>/s', $form);
        }

        $this->assertMatchesRegularExpression('/<Textarea\s+(?=[^>]*name="description")(?=[^>]*:default-value=)[^>]*\/>/s', $form);

        $ledger = $this->source('pages/ledger/Index.vue');
        $this->assertMatchesRegularExpression('/<NativeSelect\s+(?=[^>]*name="event_type")(?=[^>]*:default-value="filters\.event_type \?\? \'\'")[^>]*>/s', $ledger);
    }

    public function test_server_errors_of_kits_and_packing_are_displayed(): void
    {
        $dialog = $this->source('components/kits/KitFormDialog.vue');
        $kits = $this->source('pages/kits/Index.vue');
        $packing = $this->source('pages/reservations/Packing.vue');
        $inputError = $this->source('components/InputError.vue');

        $this->assertStringContainsString('<InputError :message="errors.kit" />', $dialog);
        $this->assertStringContainsString('errors.kit ??', $kits);
        $this->assertStringContainsString('{{ archiveError }}', $kits);
        $this->assertStringContainsString('errors.reservation ??', $packing);
        $this->assertSame(2, substr_count($packing, 'errors.reservation ??'), 'Both the scan and the reset must surface the reservation error.');
        $this->assertStringContainsString('role="alert"', $inputError);
    }

    public function test_lists_share_one_pagination_with_real_disabled_buttons(): void
    {
        $pagination = $this->source('components/material/SimplePagination.vue');

        $this->assertStringContainsString('Page {{ currentPage }} sur {{ lastPage }}', $pagination);
        $this->assertSame(2, preg_match_all('/<Button v-else type="button" size="sm" variant="outline" disabled>/', $pagination));
        $this->assertDoesNotMatchRegularExpression('/<Button[^>]*as-child[^>]*disabled/', $pagination, 'A disabled attribute on a link has no effect.');
        $this->assertStringContainsString('v-if="lastPage > 1"', $pagination);

        foreach ([
            'pages/equipment/Index.vue',
            'pages/reservations/Index.vue',
            'pages/ledger/Index.vue',
            'components/ledger/EquipmentLedgerPanel.vue',
        ] as $path) {
            $source = $this->source($path);

            $this->assertStringContainsString("import SimplePagination from '@/components/material/SimplePagination.vue';", $source, $path);
            $this->assertStringContainsString('<SimplePagination', $source, $path);
            $this->assertDoesNotMatchRegularExpression('/<nav\b/', $source, $path);
            // Falling back to the bare index would drop the active filters.
            $this->assertDoesNotMatchRegularExpression('/_page_url\s*\?\?/', $source, $path);
        }

        $panel = $this->source('components/ledger/EquipmentLedgerPanel.vue');
        $this->assertStringContainsString('fragment="ledger"', $panel);
        $this->assertStringContainsString(":only=\"['ledger']\"", $panel);
    }

    public function test_planning_offers_a_week_view_and_gives_phones_the_agenda(): void
    {
        $planning = $this->source('pages/reservations/Index.vue');

        $this->assertStringContainsString("import timeGridPlugin from '@fullcalendar/vue3/timegrid';", $planning);
        $this->assertFileExists(dirname(__DIR__, 2).'/node_modules/@fullcalendar/vue3/timegrid.js');
        $this->assertStringContainsString("type CalendarView = 'dayGridMonth' | 'timeGridWeek' | 'listMonth';", $planning);
        $this->assertStringContainsString("@click=\"changeCalendarView('timeGridWeek')\"", $planning);

        // Opening the calendar from the list on a phone switches to the agenda before the grid is mounted.
        $this->assertMatchesRegularExpression(
            '/function changePageView\(view: PageView\): void \{\s*if \(view === \'calendar\' && prefersAgendaView\(\)\) \{\s*calendarView\.value = \'listMonth\';/',
            $planning,
        );
        $this->assertStringContainsString("window.matchMedia('(max-width: 767px)').matches", $planning);

        // The server loads the whole six-week grid of the month, so a week straddling two months is complete:
        // no warning about missing reservations.
        $this->assertStringNotContainsString('weekLeavesLoadedMonth', $planning);
        $this->assertStringNotContainsString('chevauche deux mois', $planning);
        // A click on a time slot of the week view books from that slot, a click on a day books the working day.
        $this->assertStringContainsString('info.allDay ? null : info.dateStr.slice(11, 16),', $planning);
        $this->assertStringContainsString('let startsAt = `${day}T09:00`;', $planning);
        $this->assertStringContainsString('startsAt = `${day}T${time}`;', $planning);

        // The page scrolls, not the calendar (an agenda squeezed into the default aspect ratio is unusable on phones).
        $this->assertMatchesRegularExpression('/headerToolbar: false,\s*(?:\/\/[^\n]*\n\s*)*height: \'auto\',/', $planning);

        // FullCalendar's skeleton forces the right and bottom borders of grid cells to 0: the week grid is drawn
        // with top and inline-start borders, and its events stack the time above the title.
        // The week grid classes live in the shared theme so every time grid draws the same borders.
        preg_match('/timeGridWeek: \{.*?\n        \},\n/s', $planning, $weekOptions);
        $this->assertNotEmpty($weekOptions, 'The week view options must exist.');
        $this->assertStringContainsString('...kizaiTimeGridTheme,', $weekOptions[0]);
        preg_match('/export const kizaiTimeGridTheme: CalendarOptions = \{.*?\n\};\n/s', $this->source('lib/fullCalendarTheme.ts'), $timeGridTheme);
        $this->assertNotEmpty($timeGridTheme, 'The time grid theme must exist.');
        $this->assertStringContainsString("slotLaneClass: 'border-border h-10 border-t',", $timeGridTheme[0]);
        $this->assertStringContainsString("'border-border border-l'", $timeGridTheme[0]);
        $this->assertDoesNotMatchRegularExpression('/\bborder-[rb]\b/', $timeGridTheme[0]);
        $this->assertStringContainsString("blockEventInnerClass: 'items-start! px-1.5! py-1!',", $timeGridTheme[0]);
        $this->assertMatchesRegularExpression('/v-else-if="\s*arg\.view\.type === \'timeGridWeek\'\s*"/', $planning);

        foreach ([
            "pageView === 'calendar'",
            "pageView === 'list'",
            "calendarView === 'dayGridMonth'",
            "calendarView === 'timeGridWeek'",
            "calendarView === 'listMonth'",
        ] as $state) {
            $this->assertStringContainsString(':aria-pressed="'.$state.'"', $planning);
        }
    }

    public function test_equipment_detail_page_shows_the_identification_and_value_details(): void
    {
        $show = $this->source('pages/equipment/Show.vue');

        foreach ([
            'id="identification-title"',
            'Identification',
            "equipmentItem.category?.name ?? 'Sans catégorie'",
            'Fabricant et modèle',
            '{{ equipmentItem.serial_number }}',
            'Date d’acquisition',
            '{{ equipmentItem.description }}',
            'v-for="detail in valueDetails"',
            "typeof item.purchase_price_cents === 'number'",
            "typeof item.replacement_value_cents === 'number'",
            'item.warranty_until',
            'item.supplier',
            'item.invoice_reference',
        ] as $needle) {
            $this->assertStringContainsString($needle, $show);
        }
    }

    public function test_scanner_can_stay_open_and_packing_uses_it_with_a_manual_sync(): void
    {
        $scanner = $this->source('components/scanning/MobileQrScanner.vue');
        $packing = $this->source('pages/reservations/Packing.vue');

        $this->assertStringContainsString('continuous?: boolean;', $scanner);
        $this->assertStringContainsString('const repeatedCodeDelayMilliseconds = 2000;', $scanner);
        $this->assertStringContainsString('navigator.vibrate(pattern)', $scanner);
        $this->assertMatchesRegularExpression('/if \(!props\.continuous\) \{\s*emit\(\'decoded\', code\);\s*stopScanner\(\);/', $scanner);
        $this->assertStringContainsString('role="alert"', $scanner);

        $this->assertMatchesRegularExpression('/<MobileQrScanner\s+continuous\b/', $packing);
        $this->assertStringContainsString('@click="queue.syncNow"', $packing);
        $this->assertStringContainsString('Synchroniser', $packing);
        // Continuous scans and the offline replay share one request state: they are sent one at a time.
        $this->assertStringContainsString('lastSubmission.then(() => sendCode(code))', $packing);
        // The refusal reason is read inside the serialized send, before the next queued scan replaces the
        // errors of the shared request state, and travels with the rejection.
        $this->assertStringContainsString('class ScanRejectedError extends Error {}', $packing);
        $this->assertMatchesRegularExpression(
            '/async function sendCode\(code: string\): Promise<void> \{.*?if \(!response\) \{.*?throw new ScanRejectedError\(\s*errors\.code \?\? errors\.reservation \?\? scanFailedMessage,\s*\);/s',
            $packing,
        );
        $this->assertMatchesRegularExpression(
            '/catch \(error\) \{\s*scanError\.value =\s*error instanceof ScanRejectedError\s*\? error\.message\s*: scanFailedMessage;/',
            $packing,
        );
        $this->assertDoesNotMatchRegularExpression('/catch \{\s*const errors = scanHttp\.errors/', $packing);
    }

    public function test_lists_use_thumbnails_and_condition_reports_name_their_item(): void
    {
        $this->assertStringContainsString(':src="kit.thumbnail_url ?? kit.image_url"', $this->source('pages/kits/Index.vue'));

        $history = $this->source('components/condition-reports/ConditionReportHistory.vue');
        $this->assertStringContainsString('v-if="showItem && report.equipment_item"', $history);
        $this->assertStringContainsString('{ showItem: true }', $history);
        $this->assertStringContainsString('report.equipment_item.asset_tag', $history);
        $this->assertStringContainsString('report.equipment_item.name', $history);
    }

    /**
     * @return list<string>
     */
    private function vueFiles(): array
    {
        $files = [];

        foreach (self::CONVERTED_DIRECTORIES as $directory) {
            /** @var iterable<SplFileInfo> $iterator */
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->resourcePath($directory), FilesystemIterator::SKIP_DOTS),
            );

            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'vue') {
                    $files[] = $file->getPathname();
                }
            }
        }

        sort($files);

        return $files;
    }

    private function source(string $path): string
    {
        return $this->read($this->resourcePath($path));
    }

    private function resourcePath(string $path): string
    {
        return dirname(__DIR__, 2).'/resources/js/'.$path;
    }

    private function read(string $path): string
    {
        $source = @file_get_contents($path);

        if (! is_string($source)) {
            throw new RuntimeException("The {$path} source file could not be read.");
        }

        return $source;
    }
}
