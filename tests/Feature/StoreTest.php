<?php

namespace Tests\Feature;

use App\Models\Address;
use App\Models\Order;
use App\Models\Product;
use App\Models\Region;
use App\Models\Store;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Toko Online: templates, the storefront, and a cart of several products checked out as one order. */
class StoreTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    private Region $dest;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.kiriminaja.key' => 'v4.local.platform-key', 'services.kiriminaja.sandbox' => true]);
        Http::fake([
            'tdev.kiriminaja.com/api/mitra/v6.1/addresses*' => fn ($r) => Http::response(['status' => true, 'data' => [
                str_contains(strtoupper((string) ($r['search'] ?? '')), 'KEBON')
                    ? ['district_id' => 501, 'district_name' => 'KEBON JERUK', 'city_name' => 'JAKARTA BARAT']
                    : ['district_id' => 777, 'district_name' => 'CIRACAS', 'city_name' => 'JAKARTA TIMUR'],
            ]]),
            'tdev.kiriminaja.com/api/mitra/v6.1/shipping_price' => Http::response(['status' => true, 'results' => [
                ['courier' => 'jne', 'courier_name' => 'JNE', 'service_type' => 'REG', 'cost' => 12000, 'etd' => '2-3'],
                ['courier' => 'jnt', 'courier_name' => 'J&T', 'service_type' => 'EZ', 'cost' => 10000, 'etd' => '2-4'],
            ]]),
        ]);
        $this->seller = User::factory()->create(['store_name' => 'Toko Ani', 'cod_fee_percent' => 2]);
        $origin = Region::create(['province' => 'DKI JAKARTA', 'city' => 'JAKARTA BARAT', 'district' => 'KEBON JERUK', 'island' => 'Jawa']);
        $this->dest = Region::create(['province' => 'DKI JAKARTA', 'city' => 'JAKARTA TIMUR', 'district' => 'CIRACAS', 'island' => 'Jawa']);
        $a = new Address(['label' => 'Gudang', 'name' => 'G', 'phone' => '0812', 'address' => 'Jl. A', 'region_id' => $origin->id, 'is_default' => true]);
        $a->user_id = $this->seller->id;
        $a->save();
    }

    private function product(string $name, array $attrs = []): Product
    {
        $p = new Product($attrs + ['name' => $name, 'slug' => \Illuminate\Support\Str::slug($name), 'type' => 'physical', 'price' => 50000, 'weight' => 300, 'status' => 'active', 'category' => 'Atasan']);
        $p->user_id = $this->seller->id;
        $p->save();

        return $p;
    }

    private function store(array $extra = []): Store
    {
        Sanctum::actingAs($this->seller);
        $this->postJson('/api/store', ['template' => 'fashion'])->assertCreated();
        $store = Store::sole();
        $store->forceFill($extra + ['is_published' => true])->save();

        return $store;
    }

    public function test_seller_creates_store_from_template_and_customises_it(): void
    {
        Sanctum::actingAs($this->seller);
        $this->getJson('/api/store')->assertOk()->assertJson(['store' => null])->assertJsonCount(7, 'templates');
        $this->postJson('/api/store', ['template' => 'kuliner'])->assertCreated()->assertJsonPath('slug', 'toko-ani')->assertJsonPath('theme.primary', '#d9480f');
        $this->postJson('/api/store', ['template' => 'umum'])->assertStatus(422);
        // Template banners come with real photos shipped in public/store-templates.
        $slide = collect(Store::sole()->sections)->firstWhere('type', 'slider')['items'][0];
        $this->assertStringEndsWith('/store-templates/food-1.jpg', $slide['image']);
        $this->assertFileExists(public_path('store-templates/food-1.jpg'));
        // Sample reviews never go live by themselves.
        $this->assertFalse(collect(Store::sole()->sections)->firstWhere('type', 'testimonials')['enabled']);

        $s = $this->getJson('/api/store')->json('store');
        $s['name'] = 'Dapur Ani';
        $s['slug'] = 'dapur-ani';
        $s['is_published'] = true;
        $s['theme']['primary'] = '#123456';
        $s['sections'][0]['text'] = '<b>Promo</b> akhir bulan';
        $s['sections'][] = ['id' => 'x1', 'type' => 'evil', 'enabled' => true];
        $this->putJson('/api/store', $s)->assertStatus(422)->assertJsonValidationErrors('sections.'.(count($s['sections']) - 1).'.type');
        array_pop($s['sections']);
        $this->putJson('/api/store', $s)->assertOk()->assertJsonPath('slug', 'dapur-ani')->assertJsonPath('theme.primary', '#123456');

        // Design style is validated.
        $s['theme']['style'] = 'butik';
        $this->putJson('/api/store', $s)->assertOk()->assertJsonPath('theme.style', 'butik');
        $s['theme']['style'] = 'neon';
        $this->putJson('/api/store', $s)->assertStatus(422)->assertJsonValidationErrors('theme.style');
        $this->assertCount(4, collect(\App\Support\StoreTemplates::all())->pluck('theme.style')->unique(), 'every store style is used by a template');

        // Switching template changes the look; the sections stay when asked to keep them.
        $this->postJson('/api/store/template', ['template' => 'kecantikan', 'replace_sections' => false])->assertOk()->assertJsonPath('theme.primary', '#c2255c')
            ->assertJsonPath('sections.0.text', '<b>Promo</b> akhir bulan');
        // A taken address is refused.
        $other = User::factory()->create();
        Sanctum::actingAs($other);
        $this->postJson('/api/store', ['template' => 'umum'])->assertCreated();
        $o = $this->getJson('/api/store')->json('store');
        $o['slug'] = 'dapur-ani';
        $this->putJson('/api/store', $o)->assertStatus(422)->assertJsonValidationErrors('slug');
    }

    public function test_storefront_shows_only_own_active_physical_products(): void
    {
        $kaos = $this->product('Kaos', ['cost_price' => 20000, 'sku' => 'K-1']);
        $this->product('Draft', ['status' => 'draft']);
        $this->product('Ebook', ['type' => 'digital']);
        $store = $this->store();

        $r = $this->getJson('/api/public/stores/toko-ani')->assertOk()->assertJsonCount(1, 'products')->assertJsonPath('products.0.name', 'Kaos')
            ->assertJsonPath('categories', ['Atasan'])->assertJsonPath('origin', 'JAKARTA BARAT');
        $this->assertArrayNotHasKey('cost_price', $r->json('products.0'));
        $this->assertArrayNotHasKey('sku', $r->json('products.0'));

        $store->forceFill(['is_published' => false])->save();
        $this->getJson('/api/public/stores/toko-ani')->assertNotFound();
        $this->getJson('/api/public/stores/toko-ani?preview=1')->assertOk()->assertJsonPath('store.published', false);
        $this->assertSame(1, (int) $kaos->fresh()->id);
    }

    public function test_cart_of_several_products_becomes_one_order(): void
    {
        $kaos = $this->product('Kaos', ['track_stock' => true, 'variants' => [['name' => 'M', 'stock' => 5], ['name' => 'L', 'price' => 60000, 'stock' => 1]]]);
        $topi = $this->product('Topi', ['price' => 30000, 'sale_price' => 25000, 'track_stock' => true, 'stock' => 10, 'weight' => 100]);
        $this->store();
        $items = [['product_id' => $kaos->id, 'variant' => 'M', 'qty' => 2], ['product_id' => $kaos->id, 'variant' => 'L', 'qty' => 1], ['product_id' => $topi->id, 'qty' => 3]];

        $q = $this->postJson('/api/public/stores/toko-ani/quote', ['items' => $items, 'region_id' => $this->dest->id, 'payment_method' => 'cod'])->assertOk();
        $this->assertSame(50000 * 2 + 60000 + 25000 * 3, $q->json('subtotal'));
        $this->assertSame(10000, $q->json('shipping_cost'), 'cheapest courier by default');
        $this->assertSame((int) round((235000 + 10000) * 0.02), $q->json('cod_fee'));
        Http::assertSent(fn ($r) => str_contains($r->url(), 'shipping_price') && (int) $r['weight'] === 300 * 3 + 100 * 3);

        $res = $this->postJson('/api/public/stores/toko-ani/checkout', ['items' => $items, 'region_id' => $this->dest->id, 'payment_method' => 'cod', 'courier' => collect($q->json('rates'))->firstWhere('cost', 12000)['code'],
            'customer_name' => 'Budi', 'phone' => '081234567890', 'address' => 'Jl. Melati 1'])->assertCreated();
        $this->assertSame('Kaos (M) x2, Kaos (L) x1, Topi x3', Order::sole()->productLabel());

        $o = Order::sole();
        $this->assertSame([$kaos->id, $o->store_id, 6, 'website', 'checkout'], [$o->product_id, Store::sole()->id, $o->quantity, $o->channel, $o->source]);
        $this->assertCount(3, $o->items);
        $this->assertSame(12000, $o->shipping_cost, 'the chosen courier');
        $this->assertSame($o->subtotal + 12000 + $o->cod_fee, $o->total);
        $this->assertSame($o->code, $res->json('order.code'));
        // Stock taken per variant / product.
        $this->assertSame([3, 0], collect($kaos->fresh()->variants)->pluck('stock')->all());
        $this->assertSame(7, $topi->fresh()->stock);
        // The storefront counts every cart line as sold.
        $this->assertSame([3, 3], [collect($this->getJson('/api/public/stores/toko-ani')->json('products'))->firstWhere('id', $kaos->id)['sold'],
            collect($this->getJson('/api/public/stores/toko-ani')->json('products'))->firstWhere('id', $topi->id)['sold']]);
        // Packing shows every line.
        $this->assertCount(3, \App\Support\Packing::row($o)['items']);

        // Out of stock now: the L variant has none left.
        $this->postJson('/api/public/stores/toko-ani/checkout', ['items' => [['product_id' => $kaos->id, 'variant' => 'L', 'qty' => 1]], 'region_id' => $this->dest->id, 'payment_method' => 'cod',
            'customer_name' => 'Cici', 'phone' => '081234567891', 'address' => 'Jl. Mawar'])->assertStatus(422)->assertJsonFragment(['Maaf, Kaos sedang habis.']);
    }

    public function test_cart_rules_variants_products_and_payment(): void
    {
        $kaos = $this->product('Kaos', ['variants' => [['name' => 'M']], 'min_purchase' => 2]);
        $foreign = Product::forceCreate(['user_id' => User::factory()->create()->id, 'name' => 'Lain', 'slug' => 'lain', 'type' => 'physical', 'price' => 1000, 'status' => 'active']);
        $this->store(['settings' => ['payment_methods' => ['bank_transfer']]]);
        $q = fn ($items, $extra = []) => $this->postJson('/api/public/stores/toko-ani/quote', ['items' => $items] + $extra);

        $q([])->assertStatus(422)->assertJsonValidationErrors('items');
        $q([['product_id' => $kaos->id, 'qty' => 2]])->assertStatus(422)->assertJsonFragment(['Pilih varian untuk Kaos.']);
        $q([['product_id' => $kaos->id, 'variant' => 'M', 'qty' => 1]])->assertStatus(422)->assertJsonFragment(['Minimal pembelian Kaos adalah 2.']);
        $q([['product_id' => $foreign->id, 'qty' => 1]])->assertStatus(422)->assertJsonValidationErrors('items.0');
        $q([['product_id' => $kaos->id, 'variant' => 'M', 'qty' => 2]])->assertOk()->assertJsonPath('subtotal', 100000);

        // COD is off for this store.
        $this->postJson('/api/public/stores/toko-ani/checkout', ['items' => [['product_id' => $kaos->id, 'variant' => 'M', 'qty' => 2]], 'region_id' => $this->dest->id, 'payment_method' => 'cod',
            'customer_name' => 'Budi', 'phone' => '081234567890', 'address' => 'Jl. Melati'])->assertStatus(422)->assertJsonValidationErrors('payment_method');
        $this->assertSame(0, Order::count());
    }

    public function test_cart_payment_follows_the_products(): void
    {
        $kabel = $this->product('Kabel', ['payment_methods' => ['cod', 'epayment'], 'form_settings' => ['payment' => ['epayment' => ['channels' => ['qris', 'bca_va']]]]]);
        $topi = $this->product('Topi', ['payment_methods' => ['cod', 'bank_transfer']]);
        $this->store();
        $quote = fn ($items) => $this->postJson('/api/public/stores/toko-ani/quote', ['items' => $items, 'region_id' => $this->dest->id])->assertOk();

        $quote([['product_id' => $kabel->id, 'qty' => 1]])->assertJsonPath('payment_methods', ['cod', 'epayment'])->assertJsonPath('epayment_channels', ['bca_va', 'qris']);
        // Mixed cart: only what both products allow.
        $quote([['product_id' => $kabel->id, 'qty' => 1], ['product_id' => $topi->id, 'qty' => 1]])->assertJsonPath('payment_methods', ['cod'])->assertJsonPath('epayment_channels', []);

        $buyer = ['customer_name' => 'Budi', 'phone' => '081234567890', 'address' => 'Jl. Melati', 'region_id' => $this->dest->id];
        $this->postJson('/api/public/stores/toko-ani/checkout', $buyer + ['items' => [['product_id' => $kabel->id, 'qty' => 1]], 'payment_method' => 'bank_transfer'])
            ->assertStatus(422)->assertJsonFragment(['Metode pembayaran ini tidak tersedia untuk produk di keranjang.']);
        $this->assertSame(0, Order::count());
    }
}
