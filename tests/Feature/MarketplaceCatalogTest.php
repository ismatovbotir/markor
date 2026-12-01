<?php

namespace Tests\Feature;

use App\Domain\Offers\Models\Offer;
use App\Domain\Offers\Models\OfferCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Home: one row of items per category, the whole pool as JSON for the browser's random pick, an "All (N)" link; /marketplace: everything. */
class MarketplaceCatalogTest extends TestCase
{
    use RefreshDatabase;

    private function printers(int $n): OfferCategory
    {
        $category = OfferCategory::create(['slug' => 'printers', 'kind' => 'items', 'name_uz' => 'Printerlar', 'icon' => 'heroicon-o-printer', 'is_active' => true, 'sort_order' => 1]);
        for ($i = 1; $i <= $n; $i++) {
            Offer::create(['offer_category_id' => $category->id, 'slug' => "printer-$i", 'category' => 'printers', 'title_uz' => "Printer Model-$i",
                'description_uz' => "Tavsif $i", 'action' => 'order', 'is_active' => true, 'sort_order' => $i,
                'faq' => [['q_uz' => "Savol $i?", 'a_uz' => "Javob $i."]]]);
        }

        return $category;
    }

    public function test_home_renders_one_row_and_ships_the_whole_category_for_the_random_pick(): void
    {
        $this->printers(10);
        $html = $this->get(route('home'))->assertOk()->assertSee('Barchasi (10)')->assertSee('#cat-printers', false)->getContent();

        $this->assertStringContainsString('x-data="offerShuffle(4)"', $html);
        preg_match('~<script type="application/json" x-ref="pool">(.*?)</script>~s', $html, $m);
        $pool = json_decode($m[1] ?? 'null', true);
        $this->assertCount(10, $pool, 'every item of the category goes to the browser');
        $this->assertStringContainsString('Printer Model-10', implode('', $pool));

        // server-rendered cards: the first 4 by order (outside the JSON pool)
        $page = str_replace($m[0], '', $html);
        $this->assertStringContainsString('Printer Model-4', $page);
        $this->assertStringNotContainsString('Printer Model-5', $page);
        // FAQ markup only for the items rendered on the page
        $this->assertStringContainsString('Savol 4?', $page);
        $this->assertStringNotContainsString('Savol 5?', $page);
    }

    public function test_a_short_category_has_no_link_and_no_pool(): void
    {
        $this->printers(3);
        $html = $this->get(route('home'))->assertOk()->assertSee('Printer Model-3')->assertDontSee('Barchasi (')->getContent();
        $this->assertStringNotContainsString('offerShuffle', $html);
    }

    public function test_marketplace_shows_every_item_with_chips_and_search(): void
    {
        $this->printers(10);
        $html = $this->get(route('marketplace'))->assertOk()
            ->assertSee('Printer Model-1')->assertSee('Printer Model-10')->assertSee('Mahsulot qidirish')
            ->assertSee('href="#cat-printers"', false)->getContent();
        $this->assertStringNotContainsString('offerShuffle', $html);
        $this->assertStringNotContainsString('Barchasi (', $html);
    }
}
