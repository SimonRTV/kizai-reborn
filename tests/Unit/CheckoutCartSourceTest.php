<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class CheckoutCartSourceTest extends TestCase
{
    public function test_catalog_cart_toggle_uses_the_cart_routes_and_keeps_browsing(): void
    {
        $toggle = $this->source('components/checkouts/CartToggleButton.vue');
        $bar = $this->source('components/checkouts/CheckoutCartBar.vue');

        $this->assertStringContainsString("from '@/actions/App/Http/Controllers/CheckoutCartController'", $toggle);
        $this->assertStringNotContainsString("from '@/routes/", $toggle);
        $this->assertStringContainsString('storeEquipment as addEquipment', $toggle);
        $this->assertStringContainsString('destroyEquipment as removeEquipment', $toggle);
        $this->assertStringContainsString('storeKit as addKit', $toggle);
        $this->assertStringContainsString('destroyKit as removeKit', $toggle);
        $this->assertStringContainsString("from '@/actions/App/Http/Controllers/CheckoutController'", $bar);
        $this->assertStringContainsString('continue_browsing: true', $toggle);
        $this->assertStringContainsString('replace_station: true', $toggle);
        $this->assertStringContainsString('Ajouter au panier', $toggle);
        $this->assertStringContainsString('Dans le panier', $toggle);
        $this->assertStringContainsString('ConfirmationAction', $toggle);
        $this->assertStringNotContainsString('window.confirm', $toggle);
        $this->assertStringContainsString('Vérifiez la disponibilité avant de confirmer.', $bar);
    }

    public function test_catalog_lists_link_to_the_cart_from_the_header_and_the_floating_bar(): void
    {
        foreach (['pages/equipment/Index.vue', 'pages/kits/Index.vue'] as $path) {
            $page = $this->source($path);

            $this->assertStringContainsString("import CheckoutCartBar from '@/components/checkouts/CheckoutCartBar.vue';", $page);
            $this->assertStringContainsString('<CheckoutCartBar :count="selectedSourceCount" />', $page);
            $this->assertStringContainsString("import { create as checkoutCreate } from '@/actions/App/Http/Controllers/CheckoutController';", $page);
            $this->assertMatchesRegularExpression('/<Link :href="checkoutCreate\(\)">\s*<ShoppingCart data-icon="inline-start" \/>Panier/', $page);
            $this->assertStringContainsString('props.checkoutCart.equipment_item_ids.length +', $page);
            $this->assertStringContainsString('pb-24', $page);
        }
    }

    public function test_checkout_page_searches_the_inventory_instantly_and_cancels_stale_lookups(): void
    {
        $page = $this->source('components/checkouts/CheckoutItemPicker.vue');

        $this->assertStringContainsString('useInstantItemSearch(manualSearch', $page);
        $this->assertStringContainsString('void runAssetSearch();', $page);
        $this->assertStringContainsString('@submit.prevent="searchAssets"', $page);
        $this->assertStringContainsString('Rechercher dans', $page);
        $this->assertStringContainsString('lookupHttp.cancel()', $page);
        $this->assertStringContainsString('Saisissez au moins deux caractères.', $page);
        $this->assertStringContainsString('parseScanLabel(value, window.location.origin)', $page);
        $this->assertStringNotContainsString('<Head', $page);
    }

    public function test_walk_up_scans_keep_the_camera_and_checkout_open_and_offer_station_review(): void
    {
        $picker = $this->source('components/checkouts/CheckoutItemPicker.vue');

        $this->assertStringContainsString('continuous', $picker);
        $this->assertStringContainsString(':busy="busy"', $picker);
        $this->assertStringContainsString('url.origin === origin', $this->source('components/scanning/parseScanLabel.ts'));
        $this->assertStringContainsString('continue_browsing: true', $picker);
        $this->assertStringContainsString('preserveState: true', $picker);
        $this->assertStringContainsString('inCart(kind, id)', $picker);
        $this->assertStringContainsString(':href="stationReview"', $picker);
        $this->assertStringNotContainsString('replace_station: true', $picker);
    }

    public function test_custody_panels_post_multipart_forms_and_surface_every_line_error(): void
    {
        $handover = $this->source('components/reservations/ReservationHandoverPanel.vue');
        $return = $this->source('components/reservations/ReservationReturnPanel.vue');
        $inspection = $this->source('components/reservations/ReservationInspectionPanel.vue');

        foreach ([$handover, $return, $inspection] as $panel) {
            $this->assertStringContainsString('EvidencePhotoInput', $panel);
            $this->assertStringContainsString(':disabled="!selected[item.id]"', $panel);
            $this->assertStringContainsString('custodyItemError', $panel);
        }

        $this->assertStringContainsString("'location_id'", $inspection);
        $this->assertStringContainsString('[disposition]', $inspection);
        $this->assertStringContainsString('kizai-mustard', $inspection);
        $this->assertStringNotContainsString('kizai-amber', $inspection);
        $this->assertStringContainsString("size: 'thumb'", $this->source('components/condition-reports/ConditionReportHistory.vue'));
    }

    public function test_evidence_inputs_scale_phone_photos_down_to_the_server_pixel_limit(): void
    {
        /** @var array{max_image_pixels: int} $mediaConfig */
        $mediaConfig = require dirname(__DIR__, 2).'/config/media.php';
        $helper = $this->source('components/checkouts/evidencePhotos.ts');

        $this->assertStringContainsString(
            'export const maxEvidencePixels = '.number_format($mediaConfig['max_image_pixels'], 0, '', '_').';',
            $helper,
        );
        $this->assertStringContainsString('createImageBitmap(file)', $helper);
        $this->assertStringContainsString('new DataTransfer()', $helper);

        $input = $this->source('components/checkouts/EvidencePhotoInput.vue');

        $this->assertStringContainsString("import { fitEvidencePhotos } from '@/components/checkouts/evidencePhotos';", $input);
        $this->assertMatchesRegularExpression('/<input\s+(?=[^>]*type="file")(?=[^>]*@change="\w+")[^>]*\/>/', $input);

        // The QR checkout reuses the shared picker instead of a second file input.
        $checkout = $this->source('pages/checkouts/Create.vue');
        $this->assertStringContainsString("import EvidencePhotoInput from '@/components/checkouts/EvidencePhotoInput.vue';", $checkout);
        $this->assertStringContainsString('<EvidencePhotoInput', $checkout);
        $this->assertStringNotContainsString('type="file"', $checkout);
    }

    public function test_evidence_inputs_offer_camera_and_gallery_and_list_removable_photos(): void
    {
        $input = $this->source('components/checkouts/EvidencePhotoInput.vue');

        // A forced `capture` opens the camera directly on phones: one shot per pick and no gallery.
        $this->assertStringNotContainsString('capture=', $input);
        $this->assertStringContainsString('multiple', $input);
        $this->assertStringContainsString('const maximumPhotos = 5;', $input);
        $this->assertStringContainsString('URL.createObjectURL(file)', $input);
        $this->assertStringContainsString('URL.revokeObjectURL(photo.url)', $input);
        $this->assertStringContainsString('@click="removePhoto(photo)"', $input);
        $this->assertStringContainsString('Retirer la photo', $input);
        $this->assertStringContainsString("form?.addEventListener('reset', clearPhotos)", $input);
    }

    public function test_catalog_images_are_scaled_down_like_evidence_photos_before_upload(): void
    {
        $field = $this->source('components/equipment/CatalogImageField.vue');

        $this->assertStringContainsString("import { fitEvidencePhotos } from '@/components/checkouts/evidencePhotos';", $field);
        $this->assertStringContainsString('await fitEvidencePhotos(input);', $field);
        $this->assertMatchesRegularExpression('/<input\s+(?=[^>]*type="file")(?=[^>]*@change="selectFile")[^>]*\/>/', $field);
        $this->assertStringContainsString('réduites automatiquement', $field);
        $this->assertStringNotContainsString('capture=', $field);
    }

    private function source(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2).'/resources/js/'.$path);
    }
}
