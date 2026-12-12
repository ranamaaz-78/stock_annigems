<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\JewelleryItemStatus;
use App\Enums\LineType;
use App\Enums\StoneMovementType;
use App\Models\Branch;
use App\Models\Category;
use App\Models\DeliveryNote;
use App\Models\Invoice;
use App\Models\JewelleryItem;
use App\Models\Purity;
use App\Models\Quotation;
use App\Models\Stone;
use App\Models\StoneStockMovement;
use App\Models\User;
use App\Services\PosDocumentLoader;
use App\Services\QuotationService;
use App\Services\StoneStockService;
use Database\Seeders\MetalPuritySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Manual (not in stock) lines on quotations and delivery notes: no stock moves
 * until invoiced, and each must become a stock record first.
 */
class ManualLineTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedModuleTwo();
        $this->seed(MetalPuritySeeder::class);
    }

    private function admin(): User
    {
        return User::factory()->admin(Branch::factory()->create()->id)->create();
    }

    /**
     * @return array<string, mixed>
     */
    private function jewelleryLine(array $overrides = []): array
    {
        $purity = Purity::query()->where('name', '22K')->firstOrFail();
        $category = Category::query()->active()->first() ?? Category::factory()->create();

        return array_merge([
            'line_type' => LineType::JEWELLERY_ITEM->value,
            'is_manual' => true,
            'manual' => [
                'name' => 'Typed ring',
                'category_id' => $category->id,
                'metal_type_id' => $purity->metal_type_id,
                'purity_id' => $purity->id,
                'metal_weight' => '5.000',
                'pricing_mode' => 'fixed',
                'stones' => [['name' => 'Ruby', 'quantity' => 2, 'carat' => '0.5']],
            ],
            'quantity' => 1,
            'fixed_price' => '900',
        ], $overrides);
    }

    /**
     * @return array<string, mixed>
     */
    private function stoneLine(string $mode = 'per_piece', array $overrides = []): array
    {
        return array_merge([
            'line_type' => LineType::LOOSE_STONE->value,
            'is_manual' => true,
            'manual' => ['name' => 'Typed amethyst', 'pricing_mode' => $mode],
            'quantity' => $mode === 'per_piece' ? 3 : 1,
            'weight_grams' => $mode === 'per_piece' ? null : '2.500',
            'price_per_piece' => '20',
        ], $overrides);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function payload(array $lines): array
    {
        return [
            'walkin_name' => 'Maria Garcia',
            'walkin_phone' => '03001234567',
            'quotation_date' => now()->toDateString(),
            'discount_type' => 'none',
            'discount_value' => 0,
            'tax_type' => 'none',
            'tax_rate' => 0,
            'apply_tax' => false,
            'lines' => $lines,
        ];
    }

    private function quotation(User $admin, array $lines): Quotation
    {
        $this->actingAs($admin)->postJson(route('branch.quotations.store'), $this->payload($lines))->assertOk();

        return Quotation::query()->withoutGlobalScopes()->with('items.itemStones')->latest('id')->firstOrFail();
    }

    private function note(User $admin, array $lines): DeliveryNote
    {
        $this->actingAs($admin)->postJson(route('branch.delivery-notes.store'), $this->payload($lines))->assertOk();

        return DeliveryNote::query()->withoutGlobalScopes()->with('items.itemStones')->latest('id')->firstOrFail();
    }

    public function test_quotation_with_manual_lines_moves_no_stock_and_reloads_them(): void
    {
        $admin = $this->admin();
        $quotation = $this->quotation($admin, [$this->jewelleryLine(), $this->stoneLine('per_carat')]);

        $this->assertSame(0, JewelleryItem::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, Stone::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, StoneStockMovement::query()->withoutGlobalScopes()->count());
        $this->assertSame('950.00', (string) $quotation->grand_total); // 900 + 2.5 ct x 20
        $this->assertTrue($quotation->items->every(fn ($i) => $i->is_manual && $i->jewellery_item_id === null && $i->stone_id === null));

        $payload = app(QuotationService::class)->toPayload($quotation);
        $this->assertSame('900.00', $payload['lines'][0]['fixed_price']);
        $this->assertSame('2.500', $payload['lines'][1]['weight_grams']);

        // Saving the reloaded lines again keeps them and the total.
        $this->actingAs($admin)
            ->putJson(route('branch.quotations.update', $quotation), $this->payload($payload['lines']))
            ->assertOk();
        $this->assertSame('950.00', (string) $quotation->fresh()->grand_total);

        $this->actingAs($admin)->get(route('branch.quotations.show', $quotation))->assertOk()->assertSee('Typed ring');
        $this->actingAs($admin)->get(route('branch.quotations.edit', $quotation))->assertOk();
    }

    public function test_direct_invoice_refuses_manual_lines(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->postJson(route('branch.quotations.invoice'), $this->payload([$this->stoneLine()]) + ['payment_status' => 'pending'])
            ->assertStatus(422);

        $this->assertSame(0, Invoice::query()->withoutGlobalScopes()->count());
    }

    public function test_converting_without_resolving_makes_nothing(): void
    {
        $admin = $this->admin();
        $quotation = $this->quotation($admin, [$this->jewelleryLine()]);

        $this->actingAs($admin)
            ->postJson(route('branch.quotations.convert', $quotation), ['payment_status' => 'pending'])
            ->assertStatus(422);

        $this->assertSame(0, Invoice::query()->withoutGlobalScopes()->count());
    }

    public function test_quotation_conversion_creates_stock_then_sells_it(): void
    {
        $admin = $this->admin();
        $quotation = $this->quotation($admin, [$this->jewelleryLine(), $this->stoneLine('per_gram')]);
        [$ring, $stone] = [$quotation->items[0], $quotation->items[1]];

        $this->actingAs($admin)->post(route('branch.quotations.convert', $quotation), [
            'payment_status' => 'pending',
            'resolve' => [
                $ring->id => ['action' => 'create'],
                $stone->id => ['action' => 'create', 'cost_price' => '8', 'stock_amount' => '10'],
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $item = JewelleryItem::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame(JewelleryItemStatus::SOLD, $item->status);
        $this->assertSame('900.00', (string) $item->fixed_price);

        $lot = Stone::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertEqualsWithDelta(7.5, (float) $lot->weight_grams, 0.001);
        $this->assertSame('8.000', (string) $lot->price_per_gram);

        $invoice = Invoice::query()->withoutGlobalScopes()->with('items')->firstOrFail();
        $this->assertSame('950.00', (string) $invoice->grand_total);
        $this->assertSame($item->id, $invoice->items[0]->jewellery_item_id);
        $this->assertSame($item->item_code, $invoice->items[0]->item_code_snapshot);
        $this->assertSame($lot->id, $invoice->items[1]->stone_id);
    }

    public function test_delivery_note_attaches_existing_lot_and_cuts_it_at_issue(): void
    {
        $admin = $this->admin();
        $lot = Stone::factory()->create(['branch_id' => $admin->branch_id, 'is_active' => true]);
        app(StoneStockService::class)->apply($lot, StoneMovementType::INTAKE, 10, $admin);
        $lot->refresh();

        $note = $this->note($admin, [$this->stoneLine('per_piece', ['resolve' => ['action' => 'attach', 'code' => $lot->stone_code]])]);

        $this->assertSame(7, (int) $lot->fresh()->quantity);
        $this->assertSame($lot->id, $note->items[0]->stone_id);
        $this->actingAs($admin)->get(route('branch.delivery-notes.show', $note))->assertOk()->assertDontSee('Attach existing stock');

        // Editing it is now an ordinary stock line; the lot is not cut twice.
        $lines = app(PosDocumentLoader::class)->deliveryNote($note)['lines'];
        $this->actingAs($admin)->putJson(route('branch.delivery-notes.update', $note), $this->payload($lines))->assertOk();
        $this->assertSame(7, (int) $lot->fresh()->quantity);

        $this->actingAs($admin)->post(route('branch.delivery-notes.convert', $note), ['payment_status' => 'pending'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(7, (int) $lot->fresh()->quantity);
        $invoice = Invoice::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame(InvoiceStatus::COMPLETED, $invoice->status);
        $this->assertSame('60.00', (string) $invoice->grand_total);
    }

    public function test_delivery_note_creates_stock_and_delivers_it_at_issue(): void
    {
        $admin = $this->admin();
        $this->note($admin, [$this->jewelleryLine(['resolve' => ['action' => 'create']])]);

        $item = JewelleryItem::query()->withoutGlobalScopes()->firstOrFail();
        $this->assertSame(JewelleryItemStatus::DELIVERED, $item->status);
    }

    public function test_one_bad_line_means_no_note_and_no_stock(): void
    {
        $admin = $this->admin();

        // No choice at all, then one good and one bad choice.
        $this->actingAs($admin)
            ->postJson(route('branch.delivery-notes.store'), $this->payload([$this->jewelleryLine()]))
            ->assertStatus(422);
        $this->actingAs($admin)
            ->postJson(route('branch.delivery-notes.store'), $this->payload([
                $this->jewelleryLine(['resolve' => ['action' => 'create']]),
                $this->stoneLine('per_piece', ['resolve' => ['action' => 'attach', 'code' => 'NOPE']]),
            ]))
            ->assertStatus(422);

        $this->assertSame(0, JewelleryItem::query()->withoutGlobalScopes()->count());
        $this->assertSame(0, DeliveryNote::query()->withoutGlobalScopes()->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function customLine(string $name, string $price, int $quantity = 1): array
    {
        return [
            'line_type' => LineType::CUSTOM->value,
            'name_snapshot' => $name,
            'quantity' => $quantity,
            'price_per_piece' => $price,
        ];
    }

    public function test_custom_lines_are_charges_that_convert_without_stock(): void
    {
        $admin = $this->admin();
        $quotation = $this->quotation($admin, [
            $this->customLine('Making charge', '120'),
            $this->customLine('Stone setting', '25', 2),
        ]);

        $this->assertSame('170.00', (string) $quotation->grand_total);
        $this->assertSame('0.00', (string) $quotation->items[1]->stone_value);

        $payload = app(QuotationService::class)->toPayload($quotation);
        $this->assertSame('25.00', $payload['lines'][1]['price_per_piece']);
        $this->actingAs($admin)
            ->putJson(route('branch.quotations.update', $quotation), $this->payload($payload['lines']))
            ->assertOk();
        $this->actingAs($admin)->get(route('branch.quotations.show', $quotation))->assertOk()->assertSee('Stone setting');
        $this->actingAs($admin)->get(route('branch.quotations.edit', $quotation))->assertOk();

        $this->actingAs($admin)->post(route('branch.quotations.convert', $quotation), ['payment_status' => 'pending'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $invoice = Invoice::query()->withoutGlobalScopes()->with('items')->firstOrFail();
        $this->assertSame('170.00', (string) $invoice->grand_total);
        $this->assertSame(0, StoneStockMovement::query()->withoutGlobalScopes()->count());
        $this->actingAs($admin)->get(route('branch.invoices.show', $invoice))->assertOk()->assertSee('Making charge');
    }

    public function test_custom_line_on_delivery_note_and_direct_invoice_survives_editing(): void
    {
        $admin = $this->admin();

        $note = $this->note($admin, [$this->customLine('Polishing', '40')]);
        $lines = app(PosDocumentLoader::class)->deliveryNote($note)['lines'];
        $this->assertSame('Polishing', $lines[0]['name_snapshot']);
        $this->actingAs($admin)->post(route('branch.delivery-notes.convert', $note), ['payment_status' => 'pending'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->actingAs($admin)
            ->postJson(route('branch.quotations.invoice'), $this->payload([$this->customLine('Engraving', '15', 3)]) + ['payment_status' => 'pending'])
            ->assertOk();

        $invoice = Invoice::query()->withoutGlobalScopes()->latest('id')->firstOrFail();
        $lines = app(PosDocumentLoader::class)->invoice($invoice)['lines'];
        $this->assertCount(1, $lines);
        $this->actingAs($admin)
            ->putJson(route('branch.invoices.update', $invoice), $this->payload($lines) + ['payment_status' => 'pending'])
            ->assertOk();
        $this->assertSame('45.00', (string) $invoice->fresh()->grand_total);
    }

    public function test_custom_lines_need_a_name_and_price_and_stay_off_performas(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)
            ->postJson(route('branch.quotations.store'), $this->payload([$this->customLine('', '0')]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['lines.0.name_snapshot', 'lines.0.price_per_piece']);

        $this->actingAs($admin)
            ->postJson(route('branch.performas.store'), $this->payload([$this->customLine('Making', '10')]) + ['performa_date' => now()->toDateString()])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['lines.0.line_type']);
    }

    public function test_cashier_may_add_a_manual_line_but_not_create_stock(): void
    {
        $admin = $this->admin();
        $cashier = User::factory()->cashier($admin->branch_id)->create();
        $quotation = $this->quotation($cashier, [$this->jewelleryLine()]);

        $this->actingAs($cashier)->postJson(route('branch.quotations.convert', $quotation), [
            'payment_status' => 'pending',
            'resolve' => [$quotation->items[0]->id => ['action' => 'create']],
        ])->assertStatus(422);

        $this->assertSame(0, JewelleryItem::query()->withoutGlobalScopes()->count());
    }
}
