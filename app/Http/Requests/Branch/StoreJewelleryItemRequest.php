<?php

namespace App\Http\Requests\Branch;

use App\Enums\JewelleryItemStatus;
use App\Http\Requests\Concerns\RejectsAttributionInput;
use App\Http\Requests\Concerns\RespondsWithJsonValidation;
use App\Models\JewelleryItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * StoreJewelleryItemRequest
 *
 * Create payload. item_code, barcode, qr_token, and stone totals are
 * stripped. Metal weight is typed by staff and stored as net_weight;
 * gross weight is derived on save (metal + stone grams), never typed.
 */
class StoreJewelleryItemRequest extends FormRequest
{
    use RejectsAttributionInput;
    use RespondsWithJsonValidation;

    /**
     * Actor may create jewellery.
     */
    public function authorize(): bool
    {
        return $this->user()?->can('create', JewelleryItem::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->itemRules();
    }

    /**
     * Shared create/update field rules.
     *
     * @return array<string, mixed>
     */
    public function itemRules(): array
    {
        $grossMax = (float) config('annigems.jewellery.gross_weight_max', 5000);
        $qtyMax = (int) config('annigems.jewellery.allocation_quantity_max', 10000);
        $imageMax = (int) config('annigems.jewellery.image_max_kilobytes', 2048);
        $imageCount = (int) config('annigems.jewellery.image_max_count', 8);

        return [
            'category_id' => ['required', 'integer', Rule::exists('categories', 'id')->where('is_active', 1)->whereNull('deleted_at')],
            'sub_category_id' => ['nullable', 'integer', 'exists:sub_categories,id'],
            'name' => ['required', 'string', 'max:200'],
            'metal_type_id' => ['required', 'integer', Rule::exists('metal_types', 'id')->where('is_active', 1)->whereNull('deleted_at')],
            'purity_id' => ['required', 'integer', 'exists:purities,id'],
            // Sale/net weight is the metal grams staff type — never derived from stones.
            // Gross weight is not typed: the server works it out as metal + stone grams.
            'metal_weight' => ['required', 'numeric', 'gt:0', 'decimal:0,3', 'max:'.$grossMax],
            'status' => ['required', Rule::in(JewelleryItemStatus::usableValues())],
            // fixed: the typed price is the selling price. calculated: priced at sale time.
            'pricing_mode' => ['nullable', Rule::in([JewelleryItem::PRICING_FIXED, JewelleryItem::PRICING_CALCULATED])],
            'fixed_price' => ['exclude_unless:pricing_mode,'.JewelleryItem::PRICING_FIXED, 'required', 'numeric', 'gt:0', 'decimal:0,2', 'max:99999999'],
            'description' => ['nullable', 'string', 'max:2000'],
            'stones' => ['nullable', 'array'],
            'stones.*.uuid' => ['required', 'uuid'],
            // Pieces for a piece or carat lot, grams for a per-gram lot. Which
            // one a lot needs depends on the lot, so the allocation service
            // makes the final call; here at least one must be sent.
            'stones.*.quantity' => ['required_without:stones.*.weight_grams', 'nullable', 'integer', 'min:1', 'max:'.$qtyMax],
            'stones.*.weight_grams' => ['nullable', 'numeric', 'gt:0', 'decimal:0,3', 'max:9999999'],
            // Stones that came with the piece and are not in the stone list: typed in,
            // description only. They move no stock and carry no cost.
            'manual_stones' => ['nullable', 'array', 'max:50'],
            'manual_stones.*.name' => ['required', 'string', 'max:150'],
            'manual_stones.*.shape' => ['nullable', 'string', 'max:60'],
            'manual_stones.*.size' => ['nullable', 'string', 'max:40'],
            'manual_stones.*.carat' => ['nullable', 'numeric', 'gt:0', 'decimal:0,3', 'max:9999'],
            'manual_stones.*.quantity' => ['required', 'integer', 'min:1', 'max:'.$qtyMax],
            'images' => ['nullable', 'array', 'max:'.$imageCount],
            'images.*' => ['file', 'max:'.$imageMax],
            'primary_image_id' => ['nullable', 'integer'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'category_id.required' => __('Select a category.'),
            'category_id.exists' => __('Select an active category.'),
            'name.required' => __('Enter an item name.'),
            'metal_type_id.required' => __('Select a metal type.'),
            'purity_id.required' => __('Select a purity.'),
            'metal_weight.required' => __('Enter metal weight in grams.'),
            'metal_weight.gt' => __('Metal weight must be greater than zero.'),
            'metal_weight.max' => __('Metal weight is unusually high. Check for a typing error.'),
            'metal_weight.decimal' => __('Metal weight allows at most three decimal places.'),
            'pricing_mode.required' => __('Choose how this piece is priced.'),
            'fixed_price.required' => __('Enter the selling price.'),
            'fixed_price.gt' => __('The selling price must be greater than zero.'),
            'fixed_price.decimal' => __('The selling price allows at most two decimal places.'),
            'status.in' => __('That status cannot be set from jewellery management.'),
            'stones.*.quantity.min' => __('Stone quantity must be at least 1.'),
            'stones.*.quantity.required_without' => __('Enter the pieces or grams used for each stone.'),
            'stones.*.weight_grams.gt' => __('Stone grams must be greater than zero.'),
            'stones.*.weight_grams.decimal' => __('Stone grams allow at most three decimal places.'),
        ];
    }
}
