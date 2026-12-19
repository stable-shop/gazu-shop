<?php

namespace Tests\Feature\Gazu;

use App\Models\Product;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Регресія: автодоповнення пошуку (/api/search/suggest) не бачило артикул,
 * що лежить у cross_code/extra_codes, і не збігало «1092073900» з «10920739-00».
 * Повний пошук /search ці колонки вже враховував — підказки відставали.
 */
class SearchSuggestCodeTest extends TestCase
{
    use LazilyRefreshDatabase;

    #[DataProvider('queries')]
    public function test_suggest_finds_product_by_code_in_any_format(string $q): void
    {
        $p = Product::factory()->create(['is_active' => true, 'sku' => 'GZ-777', 'cross_code' => '10920739-00']);

        $this->getJson('/api/search/suggest?'.http_build_query(['q' => $q]))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('items.0.id', $p->id);
    }

    public static function queries(): array
    {
        return [
            'with dash' => ['10920739-00'],
            'no dash'   => ['1092073900'],
            'space'     => ['10920739 00'],
        ];
    }

    public function test_suggest_finds_code_in_extra_codes(): void
    {
        $p = Product::factory()->create(['is_active' => true, 'extra_codes' => ['0986-AF1-234', 'X9']]);

        $this->getJson('/api/search/suggest?q=0986AF1234')->assertOk()->assertJsonPath('items.0.id', $p->id);
    }
}
