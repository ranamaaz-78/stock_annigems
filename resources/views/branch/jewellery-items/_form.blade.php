{{-- Dense jewellery item form. Stone rows are allocated packets, not free-text; their cost shows only to users who may see cost. --}}
@php
    $item = $item ?? null;
    $showCost = auth()->user()?->hasPermission('items.view_cost') ?? false;
    // Typed-in stones (no stone list entry); a failed save brings back what was typed.
    $manual = old('manual_stones', $item
        ? $item->itemStones->whereNull('stone_id')->map(fn ($row) => [
            'name' => $row->stone_name_snapshot,
            'shape' => $row->shape_snapshot,
            'size' => $row->cut_snapshot,
            'carat' => $row->carat_snapshot > 0 ? rtrim(rtrim((string) $row->carat_snapshot, '0'), '.') : '',
            'quantity' => (int) $row->quantity,
        ])->values()->all()
        : []);
    $allocated = $item
        ? $item->itemStones->whereNotNull('stone_id')->map(function ($row) use ($showCost) {
            $stone = $row->stone;
            return [
                'uuid' => $stone?->uuid,
                'stone_code' => $row->stone_code_snapshot,
                'name' => $row->stone_name_snapshot,
                'carat' => (string) $row->carat_snapshot,
                'quantity' => (int) $row->quantity,
                'available' => (int) ($stone?->quantity ?? 0),
                'mode' => $row->pricing_mode?->value ?? $stone?->pricing_mode?->value,
                'grams' => $row->weight_grams === null ? null : (string) $row->weight_grams,
                'available_grams' => $stone?->weight_grams === null ? null : (string) $stone->weight_grams,
                'rate' => $showCost ? (string) $row->unit_rate : null,
                'cost' => $showCost ? (string) $row->line_cost : null,
                'type' => $row->stone_type_snapshot,
                'shape' => $row->shape_snapshot,
            ];
        })->values()
        : collect();
@endphp

<div class="grid grid-cols-1 lg:grid-cols-12 gap-4"
     data-jewellery-root
     data-lookup-url="{{ route('branch.jewellery-items.stones.lookup') }}"
     data-search-url="{{ route('branch.jewellery-items.stones.search') }}"
     data-subs-url="{{ url('/branch/jewellery-items/categories/__UUID__/sub-categories') }}"
     data-purities-url="{{ url('/branch/metals/__UUID__/purities') }}"
     data-grams-per-carat="{{ $gramsPerCarat }}"
     data-show-cost="{{ $showCost ? '1' : '0' }}"
     data-scanner="{{ json_encode($scanner) }}"
     data-allocated="{{ $allocated->toJson() }}"
     data-manual="{{ json_encode(array_values($manual)) }}"
     data-selected-sub="{{ old('sub_category_id', $item->sub_category_id ?? '') }}"
     data-selected-purity="{{ old('purity_id', $item->purity_id ?? '') }}">

    <div class="lg:col-span-8 bg-surface-container-lowest border border-outline-variant rounded-lg p-4 flex flex-col gap-6">
        <section>
            <h2 class="text-headline-sm border-b border-outline-variant pb-2 mb-3">{{ __('Basic info') }}</h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3">
                <div data-field class="form-field">
                    <label for="category_id" class="form-label">{{ __('Category') }}<span class="form-label__required"> *</span></label>
                    <select id="category_id" name="category_id" required class="input-field {{ $errors->has('category_id') ? 'is-invalid' : '' }}" data-category>
                        <option value="">{{ __('Select…') }}</option>
                        @foreach($categories as $category)
                            <option value="{{ $category->id }}" data-uuid="{{ $category->uuid }}" @selected((string) old('category_id', $item->category_id ?? '') === (string) $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </select>
                    <p data-error-for="category_id" class="form-error {{ $errors->has('category_id') ? '' : 'is-hidden' }}">{{ $errors->first('category_id') }}</p>
                </div>
                <div data-field class="form-field">
                    <label for="sub_category_id" class="form-label">{{ __('Sub-category') }}</label>
                    <select id="sub_category_id" name="sub_category_id" class="input-field" data-sub-category>
                        <option value="">{{ __('None') }}</option>
                    </select>
                    <p data-error-for="sub_category_id" class="form-error {{ $errors->has('sub_category_id') ? '' : 'is-hidden' }}">{{ $errors->first('sub_category_id') }}</p>
                </div>
                <div class="sm:col-span-2">
                    <x-form.input name="name" :label="__('Name')" :value="$item->name ?? null" required maxlength="200" />
                </div>
                <div data-field class="form-field">
                    <label class="form-label">{{ __('Item code') }}</label>
                    <input type="text" class="input-field" value="{{ $item->item_code ?? __('Assigned on save') }}" readonly>
                </div>
                <x-form.select name="status" :label="__('Status')" :options="collect($statuses)->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all()" :value="old('status', $item?->status->value ?? 'available')" required />
            </div>
        </section>

        <section>
            <h2 class="text-headline-sm border-b border-outline-variant pb-2 mb-3">{{ __('Metal') }}</h2>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div data-field class="form-field">
                    <label for="metal_type_id" class="form-label">{{ __('Metal type') }}<span class="form-label__required"> *</span></label>
                    <select id="metal_type_id" name="metal_type_id" required class="input-field {{ $errors->has('metal_type_id') ? 'is-invalid' : '' }}" data-metal>
                        <option value="">{{ __('Select…') }}</option>
                        @foreach($metals as $metal)
                            <option value="{{ $metal->id }}" data-uuid="{{ $metal->uuid }}" @selected((string) old('metal_type_id', $item->metal_type_id ?? '') === (string) $metal->id)>{{ $metal->name }}</option>
                        @endforeach
                    </select>
                    <p data-error-for="metal_type_id" class="form-error {{ $errors->has('metal_type_id') ? '' : 'is-hidden' }}">{{ $errors->first('metal_type_id') }}</p>
                </div>
                <div data-field class="form-field">
                    <label for="purity_id" class="form-label">{{ __('Purity') }}<span class="form-label__required"> *</span></label>
                    <select id="purity_id" name="purity_id" required class="input-field {{ $errors->has('purity_id') ? 'is-invalid' : '' }}" data-purity>
                        <option value="">{{ __('Select…') }}</option>
                    </select>
                    <p data-error-for="purity_id" class="form-error {{ $errors->has('purity_id') ? '' : 'is-hidden' }}">{{ $errors->first('purity_id') }}</p>
                </div>
            </div>
        </section>

        <section data-stone-tabs>
            <h2 class="text-headline-sm border-b border-outline-variant pb-2 mb-3">{{ __('Stones') }}</h2>
            <div class="report-tabs" role="tablist" aria-label="{{ __('Stones') }}">
                <button type="button" role="tab" class="report-tabs__tab report-tabs__tab--active" id="stone-tab-listed" aria-controls="stone-panel-listed" aria-selected="true" data-stone-tab="listed">
                    {{ __('Stones') }} <span class="stone-tabs__count" data-tab-count="listed"></span>
                </button>
                <button type="button" role="tab" class="report-tabs__tab" id="stone-tab-manual" aria-controls="stone-panel-manual" aria-selected="false" data-stone-tab="manual">
                    {{ __('Stones not in the stone list') }} <span class="stone-tabs__count" data-tab-count="manual"></span>
                </button>
            </div>

            <div role="tabpanel" id="stone-panel-listed" aria-labelledby="stone-tab-listed" data-stone-panel="listed">
            <p class="text-body-sm text-on-surface-variant mb-3">{{ __('Scan a packet barcode or search by name. Scanning an already-added packet increases its quantity. A stone priced per gram is added by the grams used. Stock is deducted only when you save.') }}@if($showCost) {{ __('The price of each stone is worked out from its own rate.') }}@endif</p>
            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 mb-3">
                <div data-scan-wrap>
                    <label class="form-label" for="jewellery-scan">{{ __('Scan packet') }}</label>
                    <div class="flex gap-2">
                        <input id="jewellery-scan" type="text" class="input-field" data-scan-input autocomplete="off" placeholder="{{ __('Scan or type stone code') }}">
                        <x-btn type="button" variant="secondary" data-lookup-button>{{ __('Lookup') }}</x-btn>
                    </div>
                    <p data-scan-message class="form-error is-hidden mt-1"></p>
                </div>
                <div>
                    <label class="form-label" for="jewellery-search">{{ __('Search by name') }}</label>
                    {{-- Select2 AJAX: search registered stones without dumping the whole catalog. --}}
                    <select
                        id="jewellery-search"
                        class="input-field"
                        data-stone-search
                        data-ajax-url="{{ route('branch.jewellery-items.stones.search') }}"
                        data-ajax-collection="stones"
                    >
                        <option value="">{{ __('Search by name or code…') }}</option>
                    </select>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="table-admin stone-alloc">
                    <thead>
                        <tr>
                            <th>{{ __('Stone') }}</th>
                            <th class="table-admin__num">{{ __('Carat') }}</th>
                            <th>{{ __('Used') }}</th>
                            <th class="table-admin__num">{{ __('Available') }}</th>
                            @if($showCost)
                                <th class="table-admin__num">{{ __('Rate') }}</th>
                                <th class="table-admin__num">{{ __('Cost') }}</th>
                            @endif
                            <th></th>
                        </tr>
                    </thead>
                    <tbody data-stone-rows></tbody>
                    @if($showCost)
                        <tfoot>
                            <tr>
                                <th colspan="5" class="stone-alloc__total-label">{{ __('Total stone cost') }}</th>
                                <td class="table-admin__num font-data-mono" data-stone-cost-total>0.000</td>
                                <td></td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
            <p data-error-for="stones" class="form-error {{ $errors->has('stones') ? '' : 'is-hidden' }}">{{ $errors->first('stones') }}</p>
            <div data-stone-fields></div>
            </div>

            {{-- Stones that came with the piece and are not in the stone list: typed in, description only. They move no stock and carry no cost. --}}
            <div role="tabpanel" id="stone-panel-manual" aria-labelledby="stone-tab-manual" data-stone-panel="manual" hidden>
            <p class="text-body-sm text-on-surface-variant mb-3">{{ __('For a piece bought with its stones already set. Type each stone here. They are kept on this piece only: no stock is taken and no stone is added to the list.') }}</p>
            <div class="overflow-x-auto">
                <table class="table-admin stone-alloc">
                    <thead>
                        <tr>
                            <th>{{ __('Stone name') }}</th>
                            <th>{{ __('Shape') }}</th>
                            <th>{{ __('Size') }}</th>
                            <th class="table-admin__num">{{ __('Carat (each)') }}</th>
                            <th>{{ __('Quantity') }}</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody data-manual-rows></tbody>
                </table>
            </div>
            <div class="mt-2">
                <x-btn type="button" variant="secondary" data-manual-add>{{ __('Add stone row') }}</x-btn>
            </div>
            @foreach($errors->get('manual_stones.*') as $messages)
                <p class="form-error">{{ $messages[0] }}</p>
            @endforeach
            </div>
        </section>

        {{-- Metal grams are typed; stone weight comes from the stones above; gross = metal + stone grams. --}}
        <section>
            <h2 class="text-headline-sm border-b border-outline-variant pb-2 mb-3">{{ __('Weight') }}</h2>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                {{-- Typed gold/metal grams; stored as net_weight for pricing. --}}
                <x-form.input name="metal_weight" :label="__('Metal weight (g)')" type="number" :value="old('metal_weight', $item->net_weight ?? null)" required step="0.001" min="0.001" :max="config('annigems.jewellery.gross_weight_max')" data-metal-weight />
                <div data-field class="form-field">
                    <label class="form-label">{{ __('Stone weight (ct / g)') }}</label>
                    <input type="text" class="input-field font-data-mono" data-stone-weight readonly tabindex="-1" value="{{ $item ? $item->stone_weight_carat.' ct / '.$item->stone_weight_grams.' g' : '0.000 ct / 0.000 g' }}">
                </div>
                <div data-field class="form-field">
                    <label class="form-label">{{ __('Gross weight (g)') }}</label>
                    <input type="text" class="input-field font-data-mono" data-gross-weight readonly tabindex="-1" value="{{ $item ? $item->gross_weight : '0.000' }}">
                    <p class="form-help">{{ __('Metal weight + stone weight.') }}</p>
                </div>
            </div>
        </section>

        {{-- Fixed: the typed price is the selling price. Calculated: gold rate x weight + making + stones, worked out at sale time. --}}
        @php
            $pricingMode = old('pricing_mode', $item->pricing_mode ?? 'calculated');
        @endphp
        <section data-pricing-section>
            <h2 class="text-headline-sm border-b border-outline-variant pb-2 mb-3">{{ __('Pricing') }}</h2>
            <div class="flex flex-wrap gap-4 mb-3" role="radiogroup" aria-label="{{ __('Pricing') }}">
                <label class="flex items-center gap-2">
                    <input type="radio" name="pricing_mode" value="calculated" data-pricing-mode @checked($pricingMode !== 'fixed')>
                    {{ __('Calculated') }}
                </label>
                <label class="flex items-center gap-2">
                    <input type="radio" name="pricing_mode" value="fixed" data-pricing-mode @checked($pricingMode === 'fixed')>
                    {{ __('Fixed price') }}
                </label>
            </div>
            <p class="text-body-sm text-on-surface-variant mb-3" data-pricing-help-calculated>{{ __('The price is worked out at sale time: metal weight × today\'s gold rate, plus making charges, plus the stones.') }}</p>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3" data-pricing-fixed @if($pricingMode !== 'fixed') hidden @endif>
                <x-form.input name="fixed_price" :label="__('Selling price')" type="number" :value="$item->fixed_price ?? null" step="0.01" min="0.01" data-fixed-price />
                <p class="text-body-sm text-on-surface-variant sm:col-span-2 self-end">{{ __('This is the final selling price of the piece. Gold rate, making charges and stone prices are not added to it.') }}</p>
            </div>
            <p data-error-for="pricing_mode" class="form-error {{ $errors->has('pricing_mode') ? '' : 'is-hidden' }}">{{ $errors->first('pricing_mode') }}</p>
        </section>

        <section>
            <h2 class="text-headline-sm border-b border-outline-variant pb-2 mb-3">{{ __('Photos') }}</h2>
            <input type="file" name="images[]" accept="image/jpeg,image/png,image/webp" multiple class="input-field" data-image-input>
            <p class="form-help">{{ __('JPEG, PNG, or WebP. At most :count photos, :size KB each. Stored privately.', ['count' => config('annigems.jewellery.image_max_count'), 'size' => config('annigems.jewellery.image_max_kilobytes')]) }}</p>
            <p data-error-for="images" class="form-error {{ $errors->has('images') ? '' : 'is-hidden' }}">{{ $errors->first('images') }}</p>
            @if($item && $item->images->isNotEmpty())
                <div class="grid grid-cols-4 gap-2 mt-3">
                    @foreach($item->images as $image)
                        <label class="border border-outline-variant rounded p-2">
                            <img src="{{ route('branch.jewellery-items.images.show', [$item, $image]) }}" alt="" class="w-full aspect-square object-cover mb-2">
                            <span class="text-body-sm flex items-center gap-1">
                                <input type="radio" name="primary_image_id" value="{{ $image->id }}" @checked($image->is_primary)>
                                {{ __('Primary') }}
                            </span>
                        </label>
                    @endforeach
                </div>
            @endif
            <div class="mt-3">
                <x-form.textarea name="description" :label="__('Description')" :value="$item->description ?? null" rows="3" maxlength="2000" />
            </div>
        </section>

        <div class="flex justify-end gap-2 pt-2 border-t border-outline-variant">
            <x-btn href="{{ $item ? route('branch.jewellery-items.show', $item) : route('branch.jewellery-items.index') }}" variant="secondary">{{ __('Cancel') }}</x-btn>
            <x-btn type="submit" :loading-text="__('Saving...')">{{ $item ? __('Save changes') : __('Save item') }}</x-btn>
        </div>
    </div>

    <aside class="lg:col-span-4 bg-surface-container-lowest border border-outline-variant rounded-lg p-4 text-center">
        <p class="form-label mb-2">{{ __('Barcode / QR') }}</p>
        @if($item ?? false)
            <img src="{{ $barcodeUri }}" alt="{{ __('Barcode') }} {{ $item->item_code }}" class="mx-auto mb-2">
            <p class="font-data-mono text-body-sm mb-3">{{ $item->item_code }}</p>
            <img src="{{ $qrUri }}" alt="{{ __('QR') }}" class="mx-auto" width="140" height="140">
            <p class="text-body-sm text-on-surface-variant mt-2 break-all">{{ $publicUrl }}</p>
        @else
            <p class="text-body-sm text-on-surface-variant">{{ __('Barcode and public QR are generated after you save.') }}</p>
        @endif
    </aside>
</div>
