<?php

namespace Tests\Feature;

use App\Models\Currency;
use App\Models\Product;
use App\Services\Gazu\CatalogQuery;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * products.price лежить у валюті товару (price_currency), вітрина показує грн.
 * Фільтр «від/до», діапазон повзунка і сортування мусять рахувати в ГРН,
 * інакше товар за 458 ₴ ловиться діапазоном «10–11».
 */
class CatalogPriceCurrencyTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::forget('currencies:map');

        Currency::query()->update(['is_base' => false, 'is_active' => false]);
        Currency::updateOrCreate(['code' => 'UAH'], ['name' => 'Гривня', 'symbol' => '₴', 'rate' => 1, 'is_base' => true, 'is_active' => true, 'sort_order' => 0]);
        // 1 UAH = 0.025 EUR → товар за 10 EUR коштує 400 ₴.
        Currency::updateOrCreate(['code' => 'EUR'], ['name' => 'Євро', 'symbol' => '€', 'rate' => 0.025, 'is_base' => false, 'is_active' => true, 'sort_order' => 1]);
        Cache::forget('currencies:map');
    }

    private function query(string $uri): CatalogQuery
    {
        return new CatalogQuery(Request::create($uri));
    }

    private function product(string $title, float $price, string $currency): Product
    {
        return Product::factory()->create([
            'title' => $title, 'is_active' => true,
            'price' => $price, 'price_currency' => $currency,
        ]);
    }

    public function test_display_price_is_the_contract_we_filter_by(): void
    {
        $p = $this->product('Євровий', 10, 'EUR');

        $this->assertSame(400.0, (float) $p->display_price, 'перевірка вихідної умови: 10 EUR = 400 ₴');
    }

    public function test_price_filter_uses_hryvnia_not_raw_amount(): void
    {
        $eur = $this->product('Євровий', 10, 'EUR');   // 400 ₴
        $uah = $this->product('Гривневий', 400, 'UAH'); // 400 ₴

        $ids = $this->query('/catalog?min=300&max=500')->paginate(null)->pluck('id')->all();

        sort($ids);
        $this->assertEquals(collect([$eur->id, $uah->id])->sort()->values()->all(), $ids, 'обидва товари коштують 400 ₴');
    }

    public function test_raw_amount_no_longer_matches(): void
    {
        $this->product('Євровий', 10, 'EUR'); // 400 ₴, сира ціна 10

        $ids = $this->query('/catalog?min=9&max=11')->paginate(null)->pluck('id')->all();

        $this->assertCount(0, $ids, 'діапазон 9–11 ₴ не має ловити товар за 400 ₴');
    }

    public function test_price_range_is_reported_in_hryvnia(): void
    {
        $this->product('Євровий', 10, 'EUR');    // 400 ₴
        $this->product('Гривневий', 100, 'UAH'); // 100 ₴

        $range = $this->query('/catalog')->priceRange(null);

        $this->assertSame(100, $range['min']);
        $this->assertSame(400, $range['max']);
    }

    public function test_sorting_by_price_compares_hryvnia(): void
    {
        $cheapUah = $this->product('Дешевий грн', 200, 'UAH');  // 200 ₴
        $pricyEur = $this->product('Дорогий євро', 10, 'EUR');  // 400 ₴, сира ціна 10

        $asc = $this->query('/catalog?sort=price-asc')->paginate(null)->pluck('id')->all();
        $this->assertSame([$cheapUah->id, $pricyEur->id], $asc, 'сира ціна 10 < 200 не має робити євровий товар дешевшим');

        $desc = $this->query('/catalog?sort=price-desc')->paginate(null)->pluck('id')->all();
        $this->assertSame([$pricyEur->id, $cheapUah->id], $desc);
    }

    public function test_unknown_currency_falls_back_to_base(): void
    {
        // Валюта, якої немає в довіднику, не має обнуляти чи спотворювати ціну.
        $p = $this->product('Невідома валюта', 350, 'XXX');

        $ids = $this->query('/catalog?min=300&max=400')->paginate(null)->pluck('id')->all();

        $this->assertSame([$p->id], $ids);
    }
    public function test_price_filter_and_range_use_marked_up_price_of_default_group(): void
    {
        \Modules\PricingMarkup\Services\MarkupPricing::flush();
        \App\Models\CustomerGroup::query()->delete();
        \App\Models\CustomerGroup::create([
            'name' => 'retail', 'display_name' => 'Роздріб', 'markup_percentage' => 100,
            'discount_percentage' => 0, 'is_default' => true, 'is_active' => true, 'sort_order' => 0,
        ]);
        \Modules\PricingMarkup\Services\MarkupPricing::flush();

        $cheap = $this->product('Дешевий', 400, 'UAH');   // гість бачить 800 ₴
        $dear = $this->product('Дорогий', 1000, 'UAH');   // гість бачить 2000 ₴

        // 700–900 ₴ — це ціна з націнкою «Дешевого», а не його закупка 400.
        $ids = $this->query('/catalog?min=700&max=900')->paginate(null)->pluck('id')->all();
        $this->assertSame([$cheap->id], $ids);

        $range = $this->query('/catalog')->priceRange(null);
        $this->assertSame(800, $range['min']);
        $this->assertSame(2000, $range['max']);

        \Modules\PricingMarkup\Services\MarkupPricing::flush(); // статичний кеш групи не має текти в інші тести
    }

    public function test_price_filter_uses_fixed_group_price_for_guest(): void
    {
        \Modules\PricingMarkup\Services\MarkupPricing::flush();
        \App\Models\CustomerGroup::query()->delete();
        $g = \App\Models\CustomerGroup::create([
            'name' => 'retail2', 'display_name' => 'Роздріб', 'markup_percentage' => 100,
            'discount_percentage' => 0, 'is_default' => true, 'is_active' => true, 'sort_order' => 0,
        ]);
        \Modules\PricingMarkup\Services\MarkupPricing::flush();

        $withRow = $this->product('З фіксованою', 5000, 'UAH');   // націнка дала б 10000, але ціна групи 6591
        $plain = $this->product('Без рядка', 5000, 'UAH');        // 10000
        \App\Models\ProductGroupPrice::create([
            'product_id' => $withRow->id, 'customer_group_id' => $g->id,
            'price' => 6591, 'price_currency' => 'UAH', 'min_quantity' => 1,
        ]);

        $ids = $this->query('/catalog?min=6000&max=7000')->paginate(null)->pluck('id')->all();
        $this->assertSame([$withRow->id], $ids, 'фільтр має рахувати ціну групи 6591, а не 10000');

        $asc = $this->query('/catalog?sort=price-asc')->paginate(null)->pluck('id')->all();
        $this->assertSame([$withRow->id, $plain->id], $asc);

        \Modules\PricingMarkup\Services\MarkupPricing::flush();
    }
}
