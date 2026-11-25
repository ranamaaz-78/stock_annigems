{{--
    Inside a convert modal: every manual line has to become a stock record
    before the invoice is made. Expects $items (quotation or delivery note rows).
--}}
@php
    $manualItems = $items->filter(fn ($item) => \App\Services\ManualLineService::isUnresolved($item));
@endphp

@if($manualItems->isNotEmpty())
    <div class="mt-3 flex flex-col gap-3">
        <p class="form-label">{{ __('Items not in stock: choose what each one is before invoicing.') }}</p>

        @foreach($manualItems as $item)
            @php
                $isStone = $item->line_type === \App\Enums\LineType::LOOSE_STONE;
                $canCreate = auth()->user()->can('create', $isStone ? \App\Models\Stone::class : \App\Models\JewelleryItem::class);
                $details = (array) $item->manual_details;
                $mode = $details['pricing_mode'] ?? '';
                $unit = match ($mode) { 'per_carat' => 'ct', 'per_gram' => 'g', default => __('pcs') };
                $sold = $item->weight_grams !== null ? (float) $item->weight_grams : (int) $item->quantity;
                $action = old("resolve.{$item->id}.action", $canCreate ? 'create' : 'attach');
            @endphp
            <fieldset class="border border-outline-variant rounded p-3" data-resolve-line>
                <legend class="px-1">
                    <strong>{{ $item->name_snapshot }}</strong>
                    — {{ $isStone ? $sold.' '.$unit : trim($item->purity_snapshot.' '.$item->metal_snapshot).' · '.$item->net_weight_snapshot.' g' }}
                    · {{ setting_amount($item->line_total) }}
                </legend>

                <p class="mb-2">
                    {{ __('Selling price (what the client pays)') }}:
                    <strong class="font-data-mono">
                        @if($isStone)
                            {{ setting_amount((float) $item->stone_value / max(0.001, (float) $sold)) }} / {{ $mode === 'per_piece' ? __('pc') : $unit }}
                        @else
                            {{ setting_amount($item->line_total) }}
                        @endif
                    </strong>
                </p>

                <select name="resolve[{{ $item->id }}][action]" class="input-field" data-no-select2 data-resolve-action>
                    @if($canCreate)
                        <option value="create" @selected($action === 'create')>{{ __('Create new stock record') }}</option>
                    @endif
                    <option value="attach" @selected($action === 'attach')>{{ __('Attach existing stock') }}</option>
                </select>

                <div class="mt-2" data-resolve-when="attach">
                    <label class="form-label" for="resolve_code_{{ $item->id }}">{{ __('Code or barcode') }}</label>
                    <input id="resolve_code_{{ $item->id }}" type="text" name="resolve[{{ $item->id }}][code]" class="input-field" value="{{ old("resolve.{$item->id}.code") }}" maxlength="100" autocomplete="off">
                    <p class="form-help">{{ __('The invoice keeps the description, weight and price written here, so pick an item that matches.') }}</p>
                </div>

                @if($canCreate && $isStone)
                    <div class="grid grid-cols-2 gap-2 mt-2" data-resolve-when="create">
                        <div>
                            <label class="form-label" for="resolve_cost_{{ $item->id }}">{{ __('Cost price (what you paid)') }} / {{ $mode === 'per_piece' ? __('pc') : $unit }}</label>
                            <input id="resolve_cost_{{ $item->id }}" type="number" step="0.001" min="0.001" name="resolve[{{ $item->id }}][cost_price]" class="input-field" value="{{ old("resolve.{$item->id}.cost_price") }}">
                        </div>
                        <div>
                            <label class="form-label" for="resolve_amount_{{ $item->id }}">{{ __('Stock to register (:unit)', ['unit' => $unit]) }}</label>
                            <input id="resolve_amount_{{ $item->id }}" type="number" step="0.001" min="{{ $sold }}" name="resolve[{{ $item->id }}][stock_amount]" class="input-field" value="{{ old("resolve.{$item->id}.stock_amount", $sold) }}">
                        </div>
                        <p class="form-help col-span-2">{{ __('Cost price is saved in stock for stock value and profit. It is not printed and does not change the selling price.') }}</p>
                    </div>
                @endif

                @error("resolve.{$item->id}")
                    <p class="form-error">{{ $message }}</p>
                @enderror
            </fieldset>
        @endforeach

        @foreach($errors->get('lines*') as $messages)
            <p class="form-error">{{ $messages[0] }}</p>
        @endforeach
    </div>

    @once
        @push('scripts')
        <script>
            // Show only the fields of the chosen action, and require them.
            document.querySelectorAll('[data-resolve-line]').forEach((box) => {
                const action = box.querySelector('[data-resolve-action]');
                const sync = () => box.querySelectorAll('[data-resolve-when]').forEach((group) => {
                    const on = group.dataset.resolveWhen === action.value;
                    group.classList.toggle('hidden', !on);
                    group.querySelectorAll('input').forEach((input) => {
                        input.disabled = !on;
                        input.required = on;
                    });
                });
                action.addEventListener('change', sync);
                sync();
            });
        </script>
        @endpush
    @endonce
@endif
