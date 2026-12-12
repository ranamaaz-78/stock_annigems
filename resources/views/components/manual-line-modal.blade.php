{{--
    Type in an item that is not in stock yet. Quotations and delivery notes
    only; a quotation takes no stock until it is invoiced, a delivery note puts
    it into stock as it is generated. Read by modules/manual-line.js.
--}}
@php
    $categories = \App\Models\Category::query()->active()->ordered()->get();
    $metals = \App\Models\MetalType::query()->active()->ordered()->get();
    $purities = \App\Models\Purity::query()->whereIn('metal_type_id', $metals->pluck('id'))->orderBy('name')->get()
        ->map(fn ($p) => ['id' => $p->id, 'metal_type_id' => $p->metal_type_id, 'name' => $p->name])->values();
@endphp

<x-modal id="manual-line-modal" :title="__('Add manual item')">
    <div data-manual-line data-purities="{{ $purities->toJson() }}" class="flex flex-col gap-3">
        <p class="form-help" data-m-stock-help>{{ __('Not in stock. On a quotation it is added to stock when invoiced; on a delivery note, when the note is generated.') }}</p>

        <div>
            <label class="form-label" for="manual_kind">{{ __('Type') }}</label>
            <select id="manual_kind" class="input-field" data-no-select2 data-m="kind">
                <option value="jewellery_item">{{ __('Jewellery') }}</option>
                <option value="loose_stone">{{ __('Loose stone') }}</option>
                <option value="custom">{{ __('Custom item / charge') }}</option>
            </select>
        </div>
        <div>
            <label class="form-label" for="manual_name">{{ __('Name') }} *</label>
            <input id="manual_name" type="text" maxlength="150" class="input-field" data-m="name">
        </div>

        <div data-m-section="jewellery_item" class="flex flex-col gap-3">
            <div class="grid grid-cols-2 gap-3">
                <div>
                    <label class="form-label" for="manual_category">{{ __('Category') }} *</label>
                    <select id="manual_category" class="input-field" data-no-select2 data-m="category_id">
                        <option value="">{{ __('Select…') }}</option>
                        @foreach($categories as $category)
                            <option value="{{ $category->id }}">{{ $category->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label" for="manual_metal_weight">{{ __('Metal weight (g)') }} *</label>
                    <input id="manual_metal_weight" type="number" step="0.001" min="0.001" class="input-field" data-m="metal_weight">
                </div>
                <div>
                    <label class="form-label" for="manual_metal">{{ __('Metal type') }} *</label>
                    <select id="manual_metal" class="input-field" data-no-select2 data-m="metal_type_id">
                        <option value="">{{ __('Select…') }}</option>
                        @foreach($metals as $metal)
                            <option value="{{ $metal->id }}">{{ $metal->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label" for="manual_purity">{{ __('Purity') }} *</label>
                    <select id="manual_purity" class="input-field" data-no-select2 data-m="purity_id">
                        <option value="">{{ __('Select…') }}</option>
                    </select>
                </div>
                <div>
                    <label class="form-label" for="manual_pricing">{{ __('Pricing') }}</label>
                    <select id="manual_pricing" class="input-field" data-no-select2 data-m="pricing_mode">
                        <option value="calculated">{{ __('Calculated') }}</option>
                        <option value="fixed">{{ __('Fixed price') }}</option>
                    </select>
                </div>
                <div data-m-fixed hidden>
                    <label class="form-label" for="manual_fixed_price">{{ __('Selling price') }} *</label>
                    <input id="manual_fixed_price" type="number" step="0.01" min="0.01" class="input-field" data-m="fixed_price">
                </div>
            </div>
            <div>
                <p class="form-label">{{ __('Stones') }}</p>
                <div data-m-stones class="flex flex-col gap-2"></div>
                <x-btn type="button" variant="secondary" data-m-add-stone>{{ __('Add stone row') }}</x-btn>
            </div>
        </div>

        <div data-m-section="loose_stone" class="grid grid-cols-2 gap-3" hidden>
            <div>
                <label class="form-label" for="manual_stone_mode">{{ __('Sold by') }}</label>
                <select id="manual_stone_mode" class="input-field" data-no-select2 data-m="stone_mode">
                    <option value="per_piece">{{ __('Per piece') }}</option>
                    <option value="per_carat">{{ __('Per carat') }}</option>
                    <option value="per_gram">{{ __('Per gram') }}</option>
                </select>
            </div>
            <div>
                <label class="form-label" for="manual_amount">{{ __('Pieces / carats / grams') }} *</label>
                <input id="manual_amount" type="number" step="0.001" min="0.001" class="input-field" data-m="amount">
            </div>
            <div>
                <label class="form-label" for="manual_price">{{ __('Selling price per unit') }} *</label>
                <input id="manual_price" type="number" step="0.01" min="0.01" class="input-field" data-m="price">
            </div>
            <div>
                <label class="form-label" for="manual_shape">{{ __('Shape') }}</label>
                <input id="manual_shape" type="text" maxlength="60" class="input-field" data-m="shape">
            </div>
            <div>
                <label class="form-label" for="manual_size">{{ __('Size') }}</label>
                <input id="manual_size" type="text" maxlength="40" class="input-field" data-m="dimension">
            </div>
        </div>

        <div data-m-section="custom" class="grid grid-cols-2 gap-3" hidden>
            <div>
                <label class="form-label" for="manual_custom_price">{{ __('Price') }} *</label>
                <input id="manual_custom_price" type="number" step="0.01" min="0.01" class="input-field" data-m="custom_price">
            </div>
            <div>
                <label class="form-label" for="manual_custom_qty">{{ __('Qty') }}</label>
                <input id="manual_custom_qty" type="number" step="1" min="1" class="input-field" data-m="custom_qty" placeholder="1">
            </div>
        </div>

        <p class="form-error is-hidden" data-m-error>{{ __('Fill in every field marked with *.') }}</p>

        <div class="form-actions">
            <x-btn type="button" variant="secondary" data-modal-close>{{ __('Cancel') }}</x-btn>
            <x-btn type="button" data-m-save>{{ __('Add') }}</x-btn>
        </div>
    </div>
</x-modal>
