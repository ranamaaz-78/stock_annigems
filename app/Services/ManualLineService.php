<?php

namespace App\Services;

use App\Enums\LineType;
use App\Enums\StonePricingMode;
use App\Models\Category;
use App\Models\DeliveryNoteItem;
use App\Models\JewelleryItem;
use App\Models\MetalType;
use App\Models\Purity;
use App\Models\QuotationItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * ManualLineService
 *
 * A manual line is something quoted or delivered that is not in stock yet. It
 * moves no stock. This class builds such a line in the same shape a stock line
 * has, so pricing, saving and printing treat both alike. Turning it into real
 * stock is ManualLineResolver's job.
 */
class ManualLineService
{
    public function __construct(
        private JewelleryWeightService $weightService,
    ) {}

    /**
     * A manual line that still points at no stock record.
     *
     * @param  array<string, mixed>|Model  $line  A request line or any document row (invoice rows are never manual)
     */
    public static function isUnresolved(array|Model $line): bool
    {
        return ! empty($line['is_manual'])
            && empty($line['jewellery_item_id'])
            && empty($line['stone_id']);
    }

    /**
     * Build a priceable line from what was typed.
     *
     * @param  array<string, mixed>  $line  Validated request line
     * @return array<string, mixed>
     */
    public function hydrate(array $line): array
    {
        return LineType::from((string) $line['line_type']) === LineType::JEWELLERY_ITEM
            ? $this->hydrateJewellery($line)
            : $this->hydrateStone($line);
    }

    /**
     * A custom line (making charge, stone setting and the like).
     *
     * @param  array<string, mixed>  $line  Validated request line
     * @return array<string, mixed>
     */
    public function hydrateCustom(array $line): array
    {
        return [
            'line_type' => LineType::CUSTOM->value,
            'jewellery_item_id' => null,
            'stone_id' => null,
            'item_code_snapshot' => JewelleryStoneAllocationService::MANUAL_CODE,
            'name_snapshot' => trim((string) ($line['name_snapshot'] ?? '')),
            'quantity' => max(1, (int) ($line['quantity'] ?? 1)),
            'price_per_piece' => $line['price_per_piece'] ?? '0.00',
            'stones' => [],
        ];
    }

    /**
     * The editable custom line from a saved row of any document.
     *
     * @return array<string, mixed>
     */
    public function customPayload(Model $item): array
    {
        $quantity = max(1, (int) $item->quantity);

        return $this->hydrateCustom([
            'name_snapshot' => $item->name_snapshot,
            'quantity' => $quantity,
            'price_per_piece' => number_format((float) $item->line_total / $quantity, 2, '.', ''),
        ]);
    }

    /**
     * The editable line the POS and quotation form load from a saved row.
     *
     * @return array<string, mixed>
     */
    public function toPayload(QuotationItem|DeliveryNoteItem $item): array
    {
        $details = (array) $item->manual_details;
        $weighed = $item->weight_grams !== null && (float) $item->weight_grams > 0;

        $line = [
            'line_type' => $item->line_type->value,
            'is_manual' => true,
            'manual' => $details,
            'jewellery_item_id' => null,
            'stone_id' => null,
            'item_code_snapshot' => $item->item_code_snapshot,
            'name_snapshot' => $item->name_snapshot,
            'category_snapshot' => $item->category_snapshot,
            'metal_snapshot' => $item->metal_snapshot,
            'purity_snapshot' => $item->purity_snapshot,
            'purity_id_snapshot' => $details['purity_id'] ?? null,
            'gross_weight_snapshot' => (string) $item->gross_weight_snapshot,
            'net_weight_snapshot' => (string) $item->net_weight_snapshot,
            'quantity' => (int) $item->quantity,
            'gold_rate_applied' => (string) $item->gold_rate_applied,
            'making_charge_type' => $item->making_charge_type->value,
            'making_charge_value' => (string) $item->making_charge_value,
            'stones' => [],
        ];

        if ($item->line_type === LineType::JEWELLERY_ITEM) {
            $fixed = ($details['pricing_mode'] ?? null) === JewelleryItem::PRICING_FIXED;

            return array_merge($line, [
                'pricing_mode' => $fixed ? JewelleryItem::PRICING_FIXED : JewelleryItem::PRICING_CALCULATED,
                'fixed_price' => $fixed ? number_format((float) $item->line_total, 2, '.', '') : '0.00',
                'stones' => $item->itemStones->map(fn ($s): array => [
                    'stone_name_snapshot' => $s->stone_name_snapshot,
                    'stone_type_snapshot' => $s->stone_type_snapshot,
                    'carat_snapshot' => (string) $s->carat_snapshot,
                    'quantity' => (int) $s->quantity,
                    'price_per_piece' => (string) $s->price_per_piece,
                ])->values()->all(),
            ]);
        }

        $amount = $weighed ? (float) $item->weight_grams : max(1, (int) $item->quantity);

        return array_merge($line, [
            'weighed' => $weighed,
            'unit' => ($details['pricing_mode'] ?? null) === StonePricingMode::PER_CARAT->value ? 'ct' : 'g',
            'weight_grams' => $weighed ? number_format((float) $item->weight_grams, 3, '.', '') : null,
            'price_per_piece' => number_format((float) $item->stone_value / $amount, 2, '.', ''),
        ]);
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function hydrateJewellery(array $line): array
    {
        $manual = (array) ($line['manual'] ?? []);
        $category = Category::query()->find($manual['category_id'] ?? null);
        $metal = MetalType::query()->find($manual['metal_type_id'] ?? null);
        $purity = Purity::query()->find($manual['purity_id'] ?? null);

        if (! $category || ! $metal || ! $purity || (int) $purity->metal_type_id !== (int) $metal->id) {
            throw ValidationException::withMessages([
                'lines' => __('Check the category, metal and purity of the manual item.'),
            ]);
        }

        $fixed = ($manual['pricing_mode'] ?? null) === JewelleryItem::PRICING_FIXED;
        $mode = $fixed ? JewelleryItem::PRICING_FIXED : JewelleryItem::PRICING_CALCULATED;
        $submitted = array_values((array) ($line['stones'] ?? []));
        $stones = [];
        $details = [];

        foreach (array_values((array) ($manual['stones'] ?? [])) as $index => $stone) {
            $details[] = [
                'name' => trim((string) $stone['name']),
                'shape' => $stone['shape'] ?? null,
                'size' => $stone['size'] ?? null,
                'carat' => $stone['carat'] ?? null,
                'quantity' => (int) $stone['quantity'],
            ];
            $stones[] = [
                'jewellery_item_stone_id' => null,
                'stone_name_snapshot' => trim((string) $stone['name']),
                'stone_type_snapshot' => (string) ($stone['shape'] ?? ''),
                'carat_snapshot' => number_format((float) ($stone['carat'] ?? 0), 3, '.', ''),
                'shape_snapshot' => $stone['shape'] ?? null,
                'color_snapshot' => null,
                'clarity_snapshot' => null,
                'quantity' => (int) $stone['quantity'],
                'price_per_piece' => $submitted[$index]['price_per_piece'] ?? '0.00',
            ];
        }

        $net = (float) ($manual['metal_weight'] ?? 0);
        $stoneGrams = (float) $this->weightService->derive(array_map(
            fn (array $s): array => ['carat' => (float) $s['carat_snapshot'], 'quantity' => $s['quantity']],
            $stones
        ))['stone_weight_grams'];
        $name = trim((string) ($manual['name'] ?? ''));

        return [
            'line_type' => LineType::JEWELLERY_ITEM->value,
            'is_manual' => true,
            'manual_details' => [
                'name' => $name,
                'category_id' => (int) $category->id,
                'metal_type_id' => (int) $metal->id,
                'purity_id' => (int) $purity->id,
                'metal_weight' => number_format($net, 3, '.', ''),
                'pricing_mode' => $mode,
                'stones' => $details,
            ],
            'jewellery_item_id' => null,
            'stone_id' => null,
            'item_code_snapshot' => JewelleryStoneAllocationService::MANUAL_CODE,
            'name_snapshot' => $name,
            'category_snapshot' => $category->name,
            'metal_snapshot' => $metal->name,
            'purity_snapshot' => $purity->name,
            'purity_id_snapshot' => (int) $purity->id,
            'gross_weight_snapshot' => number_format($net + $stoneGrams, 3, '.', ''),
            'net_weight_snapshot' => number_format($net, 3, '.', ''),
            'quantity' => 1,
            'pricing_mode' => $mode,
            'fixed_price' => $fixed ? ($line['fixed_price'] ?? '0.00') : '0.00',
            'gold_rate_applied' => $line['gold_rate_applied'] ?? '0.00',
            'making_charge_type' => $line['making_charge_type'] ?? 'none',
            'making_charge_value' => $line['making_charge_value'] ?? '0.00',
            'stones' => $stones,
        ];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function hydrateStone(array $line): array
    {
        $manual = (array) ($line['manual'] ?? []);
        $mode = StonePricingMode::from((string) ($manual['pricing_mode'] ?? ''));
        $weighed = $mode !== StonePricingMode::PER_PIECE;
        $name = trim((string) ($manual['name'] ?? ''));

        return [
            'line_type' => LineType::LOOSE_STONE->value,
            'is_manual' => true,
            'manual_details' => [
                'name' => $name,
                'pricing_mode' => $mode->value,
                'shape' => $manual['shape'] ?? null,
                'dimension' => $manual['dimension'] ?? null,
            ],
            'jewellery_item_id' => null,
            'stone_id' => null,
            'item_code_snapshot' => JewelleryStoneAllocationService::MANUAL_CODE,
            'name_snapshot' => $name,
            'category_snapshot' => $manual['shape'] ?? null,
            'quantity' => $weighed ? 1 : max(1, (int) ($line['quantity'] ?? 1)),
            'weight_grams' => $weighed ? number_format((float) ($line['weight_grams'] ?? 0), 3, '.', '') : null,
            'price_per_piece' => $line['price_per_piece'] ?? '0.00',
            'stones' => [],
        ];
    }
}
