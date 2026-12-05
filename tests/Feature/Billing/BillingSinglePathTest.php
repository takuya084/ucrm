<?php

namespace Tests\Feature\Billing;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * フェーズ5：道を1本にする（P4）。
 * 請求の状態を変える操作のボタンが、請求ボード以外の請求系画面にないことを確認する。
 */
class BillingSinglePathTest extends TestCase
{
    /** 請求の状態を変える旧ルート。互換のためルートは残すが、画面からは呼ばない。 */
    private const STATE_CHANGING_ROUTES = [
        'billing.calculate',
        'billing.confirm',
        'billing.payment-decision',
        'billing.exports.mark-submitted',
        'billing.export-bundle',
        'billing.invoices.generate',
        'billing.invoices.update-payment',
        'billing.cap-management.calculate',
        'billing.cap-management.transition',
        'billing.cap-management.details.update',
    ];

    /** 請求ボード以外の請求系画面。 */
    private const LEGACY_PAGES = [
        'resources/js/Pages/Billing/Index.vue',
        'resources/js/Pages/Billing/Show.vue',
        'resources/js/Pages/Billing/CapManagement/Index.vue',
        'resources/js/Pages/Billing/CapManagement/Show.vue',
        'resources/js/Pages/Billing/Invoices/Index.vue',
        'resources/js/Pages/Billing/Invoices/Show.vue',
        'resources/js/Pages/Billing/Detail/Show.vue',
        'resources/js/Pages/Billing/DailyRecords/Index.vue',
    ];

    public function test_legacy_billing_pages_do_not_call_state_changing_routes(): void
    {
        foreach (self::LEGACY_PAGES as $file) {
            $source = file_get_contents(base_path($file));
            foreach (self::STATE_CHANGING_ROUTES as $name) {
                $this->assertStringNotContainsString("route('".$name."'", $source, $file.' still calls '.$name);
            }
        }
    }

    public function test_pages_that_lost_an_operation_point_to_the_board(): void
    {
        foreach (['Index.vue', 'Show.vue', 'CapManagement/Index.vue', 'CapManagement/Show.vue', 'Invoices/Index.vue', 'Invoices/Show.vue'] as $file) {
            $this->assertStringContainsString('<BillingBoardRedirect', file_get_contents(resource_path('js/Pages/Billing/'.$file)), $file);
        }
    }

    public function test_compatibility_routes_remain_registered(): void
    {
        foreach (self::STATE_CHANGING_ROUTES as $name) {
            $this->assertTrue(Route::has($name), $name);
        }
    }
}
