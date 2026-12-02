<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * EA-5: the legal pages are public pages with their own title and one h1 (they used to be the sign-in screen), and the chart's
 * keyboard stop has a role that may carry a label.
 */
class LegalPagesAndChartsAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_each_legal_page_has_its_own_title_and_a_single_h1(): void
    {
        foreach (['/privacy-policy' => 'Privacy policy', '/terms-of-service' => 'Terms of service', '/cookies' => 'Cookie policy'] as $path => $name) {
            $html = $this->get($path)->assertOk()->getContent();

            $this->assertStringContainsString("<title>{$name} · Dot.Analytics</title>", $html, $path);
            $this->assertSame(1, substr_count($html, '<h1'), "$path has one h1");
            $this->assertStringNotContainsString('Sign in · Dot.Analytics', $html, "$path is not the sign-in screen");
        }
    }

    public function test_the_legal_pages_still_say_what_the_policies_say(): void
    {
        $this->get('/privacy-policy')->assertSee('Protection of Personal Information Act', false);
        $this->get('/cookies')->assertSee('cookies', false);
    }

    public function test_a_chart_keyboard_stop_has_a_role_that_may_be_labelled(): void
    {
        $source = file_get_contents(resource_path('views/components/metrics/stage-chart.blade.php'));

        $this->assertMatchesRegularExpression('/<rect class="hit" role="group"[^>]*aria-label=/', $source);
    }

    public function test_the_unused_stock_nav_link_with_a_side_tab_is_gone(): void
    {
        $this->assertFileDoesNotExist(resource_path('views/components/responsive-nav-link.blade.php'));
    }
}
