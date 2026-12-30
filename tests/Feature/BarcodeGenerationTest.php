<?php

namespace Tests\Feature;

use App\Livewire\ProductEditor;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Support\Ean13;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class BarcodeGenerationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAs(User::factory()->admin()->create());
    }

    public function test_check_digit_matches_a_real_ean13(): void
    {
        $this->assertSame(4, Ean13::checkDigit('779000111222'));
        $this->assertTrue(Ean13::isValid('4006381333931'));
        $this->assertFalse(Ean13::isValid('4006381333932'));
    }

    public function test_internal_codes_are_sequential_valid_and_unused(): void
    {
        $first = Ean13::nextInternal();

        $this->assertSame('2000000000015', $first);
        $this->assertTrue(Ean13::isValid($first));

        Product::factory()->create(['barcode' => $first]);
        Product::factory()->create(['barcode' => '7790001112221']);

        $this->assertSame('2000000000022', Ean13::nextInternal());
    }

    public function test_generating_a_code_while_editing_saves_it(): void
    {
        $product = Product::factory()->for(Category::factory())->create(['barcode' => null, 'name' => 'Amoxicilina 15%', 'stock' => 7]);

        Livewire::test(ProductEditor::class)
            ->call('edit', $product->id)
            ->call('generateBarcode')
            ->assertSet('form.barcode', '2000000000015')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('2000000000015', $product->fresh()->barcode);
    }

    public function test_a_new_product_can_be_saved_with_a_generated_code(): void
    {
        $category = Category::factory()->create();

        Livewire::test(ProductEditor::class)
            ->call('create')
            ->call('generateBarcode')
            ->set('form.sku', 'AMX-1')
            ->set('form.name', 'Amoxicilina 15% x 100 ml')
            ->set('form.category_id', $category->id)
            ->set('form.cost_price', '1000')
            ->set('form.markup_percent', '50')
            ->set('form.initial_stock', '0')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('2000000000015', Product::sole()->barcode);
    }

    public function test_generate_does_nothing_when_the_product_already_has_a_code(): void
    {
        $product = Product::factory()->for(Category::factory())->create(['barcode' => '7790001112221']);

        Livewire::test(ProductEditor::class)
            ->call('edit', $product->id)
            ->call('generateBarcode')
            ->assertSet('form.barcode', '7790001112221')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('7790001112221', $product->fresh()->barcode);
    }

    public function test_a_generated_code_can_be_replaced_by_hand(): void
    {
        $product = Product::factory()->for(Category::factory())->create(['barcode' => null]);

        Livewire::test(ProductEditor::class)
            ->call('edit', $product->id)
            ->call('generateBarcode')
            ->set('form.barcode', '7790001112221')
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame('7790001112221', $product->fresh()->barcode);
    }
}
