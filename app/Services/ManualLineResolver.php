<?php

namespace App\Services;

use App\Enums\JewelleryItemStatus;
use App\Enums\LineType;
use App\Enums\StonePricingMode;
use App\Models\DeliveryNote;
use App\Models\DeliveryNoteItem;
use App\Models\JewelleryItem;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\Stone;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * ManualLineResolver
 *
 * Before a quotation or delivery note is invoiced, every manual line has to
 * become a real stock line: either a new record made from the typed details,
 * or an existing one picked by code. Must run inside the caller's
 * transaction, so a failed conversion also rolls back any stock made here.
 * The line's description and money are never changed.
 */
class ManualLineResolver
{
    public function __construct(
        private SalesLookupService $lookup,
        private JewelleryItemService $jewelleryItems,
        private StoneService $stones,
        private QuotationService $quotations,
    ) {}

    /**
     * Point every manual line of the document at a stock record.
     *
     * @param  array<int|string, array<string, mixed>>  $resolutions  Keyed by line id
     * @return list<array<string, mixed>>  The lines just resolved, ready to be held or taken out
     */
    public function resolve(Quotation|DeliveryNote $document, array $resolutions, User $actor): array
    {
        $resolved = [];

        foreach ($document->items as $index => $item) {
            if (! ManualLineService::isUnresolved($item)) {
                continue;
            }

            $choice = $resolutions[$item->id] ?? [];
            $action = $choice['action'] ?? null;

            if ($action !== 'create' && $action !== 'attach') {
                $this->fail($item, __('Line :line: :name is not in stock yet. Create it or attach an existing one.', ['line' => $index + 1, 'name' => $item->name_snapshot]));
            }

            $record = $action === 'create'
                ? $this->create($item, $choice, $actor)
                : $this->attach($item, trim((string) ($choice['code'] ?? '')), $actor);

            $item->forceFill($record instanceof JewelleryItem
                ? ['jewellery_item_id' => $record->id, 'item_code_snapshot' => $record->item_code]
                : ['stone_id' => $record->id, 'item_code_snapshot' => $record->stone_code]
            )->save();

            $resolved[] = [
                'line_type' => $item->line_type->value,
                'jewellery_item_id' => $item->jewellery_item_id,
                'stone_id' => $item->stone_id,
                'item_code_snapshot' => $item->item_code_snapshot,
                'quantity' => (int) $item->quantity,
                'weight_grams' => $item->weight_grams,
            ];
        }

        // Same duplicate and stock checks a normal save runs.
        if ($resolved !== []) {
            $this->quotations->assertLinesAvailable($resolved, $actor);
        }

        return $resolved;
    }

    /**
     * Make a new stock record from the line.
     *
     * @param  array<string, mixed>  $choice
     */
    private function create(QuotationItem|DeliveryNoteItem $item, array $choice, User $actor): JewelleryItem|Stone
    {
        $details = (array) $item->manual_details;

        if ($item->line_type === LineType::JEWELLERY_ITEM) {
            if (! $actor->can('create', JewelleryItem::class)) {
                $this->fail($item, __('You are not allowed to add new jewellery. Attach an existing piece.'));
            }

            return $this->jewelleryItems->create([
                'category_id' => $details['category_id'],
                'sub_category_id' => null,
                'name' => $details['name'],
                'metal_type_id' => $details['metal_type_id'],
                'purity_id' => $details['purity_id'],
                'metal_weight' => $details['metal_weight'],
                'pricing_mode' => $details['pricing_mode'],
                'fixed_price' => $item->line_total,
                'status' => JewelleryItemStatus::AVAILABLE->value,
            ], [], [], $actor, $details['stones'] ?? []);
        }

        if (! $actor->can('create', Stone::class)) {
            $this->fail($item, __('You are not allowed to add new stones. Attach an existing lot.'));
        }

        // The line's price is what it sells for; the lot is stocked at what it cost.
        $cost = (float) ($choice['cost_price'] ?? 0);
        if ($cost <= 0) {
            $this->fail($item, __('Enter the cost price of :name.', ['name' => $item->name_snapshot]));
        }

        $mode = StonePricingMode::from((string) $details['pricing_mode']);
        $sold = $mode === StonePricingMode::PER_PIECE ? (float) $item->quantity : (float) $item->weight_grams;
        $amount = (float) ($choice['stock_amount'] ?? 0) ?: $sold;

        if ($amount + 0.0005 < $sold) {
            $this->fail($item, __('The stock of :name cannot be less than the amount sold.', ['name' => $item->name_snapshot]));
        }

        $stock = match ($mode) {
            StonePricingMode::PER_CARAT => ['carat' => $amount, 'price_per_carat' => $cost],
            StonePricingMode::PER_GRAM => ['weight_grams' => $amount, 'price_per_gram' => $cost],
            default => ['pieces' => (int) ceil($amount), 'price_per_piece' => $cost],
        };

        return $this->stones->register($stock + [
            'name' => $details['name'],
            'shape' => $details['shape'] ?? null,
            'dimension' => $details['dimension'] ?? null,
            'pricing_mode' => $mode->value,
            'status' => 'in_stock',
        ], $actor);
    }

    /**
     * Use an existing record, found by code or barcode in the actor's branch.
     */
    private function attach(QuotationItem|DeliveryNoteItem $item, string $code, User $actor): JewelleryItem|Stone
    {
        if ($code === '') {
            $this->fail($item, __('Enter the code of the stock item for :name.', ['name' => $item->name_snapshot]));
        }

        $found = $this->lookup->lookup($code, $actor);

        if ($found['status'] !== 'found') {
            $this->fail($item, $found['message'] ?? __('Barcode not found.'));
        }

        if ($found['line']['line_type'] !== $item->line_type->value) {
            $this->fail($item, __(':code is not the same kind of item as :name.', ['code' => $code, 'name' => $item->name_snapshot]));
        }

        if ($item->line_type === LineType::JEWELLERY_ITEM) {
            return JewelleryItem::query()->withoutGlobalScopes()->findOrFail($found['line']['jewellery_item_id']);
        }

        $stone = Stone::query()->withoutGlobalScopes()->findOrFail($found['line']['stone_id']);

        // Pieces, carats and grams cannot stand in for each other.
        if ($stone->pricing_mode->value !== ($item->manual_details['pricing_mode'] ?? null)) {
            $this->fail($item, __(':code is not sold the same way (piece, carat or gram) as :name.', ['code' => $stone->stone_code, 'name' => $item->name_snapshot]));
        }

        return $stone;
    }

    /**
     * @return never
     */
    private function fail(QuotationItem|DeliveryNoteItem $item, string $message): void
    {
        throw ValidationException::withMessages(["resolve.{$item->id}" => $message]);
    }
}
