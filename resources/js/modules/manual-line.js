/**
 * The "Add manual item" dialog shared by the POS and the quotation form: an
 * item typed in because it is not in stock yet. It builds a line in the same
 * shape a scanned one has; the server rebuilds and checks it on save.
 */

import { t } from './i18n';

const CARAT_TO_GRAMS = 0.2;

/**
 * @param {string} value
 * @returns {string}
 */
function escapeAttr(value) {
    return String(value ?? '').replaceAll('&', '&amp;').replaceAll('"', '&quot;').replaceAll('<', '&lt;');
}

/**
 * A delivery note takes goods out now, so each manual line must say what it is
 * in stock: a new record, or an existing one. Writes line.resolve, then calls
 * onDone. With no manual lines it calls onDone straight away.
 *
 * @param {object} options
 * @param {Array<object>} options.lines
 * @param {{jewellery: boolean, stones: boolean}} options.canCreate
 * @param {string} [options.currency] Symbol shown beside the selling price.
 * @param {() => void} options.onDone
 */
export function askManualStock({ lines, canCreate, currency = '', onDone }) {
    const manual = lines.filter((line) => line.is_manual);
    const modal = document.getElementById('manual-resolve-modal');
    if (!manual.length || !modal) {
        onDone();

        return;
    }

    const list = modal.querySelector('[data-resolve-list]');
    const error = modal.querySelector('[data-resolve-error]');
    error.classList.add('is-hidden');

    list.innerHTML = manual.map((line, index) => {
        const isStone = line.line_type === 'loose_stone';
        const mayCreate = isStone ? canCreate.stones : canCreate.jewellery;
        const chosen = line.resolve || {};
        const action = chosen.action || (mayCreate ? 'create' : 'attach');
        const mode = line.manual?.pricing_mode;
        const unit = mode === 'per_carat' ? 'ct' : (mode === 'per_gram' ? 'g' : t('pcs'));
        const sold = line.weighed ? line.weight_grams : line.quantity;
        // Shown next to the cost box so the two prices are not confused.
        const price = Number(isStone ? line.price_per_piece : (line.pricing_mode === 'fixed' ? line.fixed_price : line.line_total)) || 0;
        const priceText = `${currency} ${price.toFixed(2)}${isStone ? ` / ${mode === 'per_piece' ? t('pc') : unit}` : ''}`.trim();

        return `<fieldset class="border border-outline-variant rounded p-3" data-resolve-row="${index}">
            <legend class="px-1"><strong>${escapeAttr(line.name_snapshot)}</strong></legend>
            <p class="mb-2">${t('Selling price (what the client pays)')}: <strong class="font-data-mono">${escapeAttr(priceText)}</strong></p>
            <select class="input-field" data-no-select2 data-r="action">
                ${mayCreate ? `<option value="create" ${action === 'create' ? 'selected' : ''}>${t('Create new stock record')}</option>` : ''}
                <option value="attach" ${action === 'attach' ? 'selected' : ''}>${t('Attach existing stock')}</option>
            </select>
            <div class="mt-2" data-when="attach">
                <label class="form-label">${t('Code or barcode')}</label>
                <input type="text" maxlength="100" class="input-field" autocomplete="off" data-r="code" value="${escapeAttr(chosen.code)}">
            </div>
            ${mayCreate && isStone ? `<div class="grid grid-cols-2 gap-2 mt-2" data-when="create">
                <div>
                    <label class="form-label">${t('Cost price (what you paid)')} / ${mode === 'per_piece' ? t('pc') : unit}</label>
                    <input type="number" step="0.001" min="0.001" class="input-field" data-r="cost_price" value="${escapeAttr(chosen.cost_price)}">
                </div>
                <div>
                    <label class="form-label">${t('Stock to register')} (${unit})</label>
                    <input type="number" step="0.001" min="${escapeAttr(sold)}" class="input-field" data-r="stock_amount" value="${escapeAttr(chosen.stock_amount || sold)}">
                </div>
                <p class="form-help col-span-2">${t('Cost price is saved in stock for stock value and profit. It is not printed and does not change the selling price.')}</p>
            </div>` : ''}
        </fieldset>`;
    }).join('');

    list.querySelectorAll('[data-resolve-row]').forEach((row) => {
        const select = row.querySelector('[data-r="action"]');
        const sync = () => row.querySelectorAll('[data-when]').forEach((group) => {
            group.classList.toggle('hidden', group.dataset.when !== select.value);
        });
        select.addEventListener('change', sync);
        sync();
    });

    modal.querySelector('[data-resolve-confirm]').onclick = () => {
        let complete = true;

        list.querySelectorAll('[data-resolve-row]').forEach((row) => {
            const get = (key) => row.querySelector(`[data-r="${key}"]`)?.value.trim() || null;
            const action = get('action');
            const choice = action === 'attach'
                ? { action, code: get('code') }
                : { action, cost_price: get('cost_price'), stock_amount: get('stock_amount') };
            const line = manual[Number(row.dataset.resolveRow)];

            if (action === 'attach' && !choice.code) complete = false;
            if (action === 'create' && line.line_type === 'loose_stone' && !(Number(choice.cost_price) > 0)) complete = false;
            line.resolve = choice;
        });

        error.classList.toggle('is-hidden', complete);
        if (!complete) return;

        modal.classList.add('hidden');
        onDone();
    };

    modal.classList.remove('hidden');
}

/**
 * @param {object} options
 * @param {object} [options.rateMap] Today's gold rate per purity id.
 * @param {(line: object) => void} options.onAdd
 */
export function bindManualLine({ rateMap = {}, onAdd, stockKinds = () => true }) {
    const root = document.querySelector('[data-manual-line]');
    if (!root) return;

    const field = (name) => root.querySelector(`[data-m="${name}"]`);
    const stonesWrap = root.querySelector('[data-m-stones]');
    const error = root.querySelector('[data-m-error]');
    let purities = [];
    try {
        purities = JSON.parse(root.dataset.purities || '[]');
    } catch (e) {
        console.error('manual-line: bad purity list', e);
    }

    const sync = () => {
        const kind = field('kind').value;
        root.querySelectorAll('[data-m-section]').forEach((section) => {
            section.hidden = section.dataset.mSection !== kind;
        });
        root.querySelector('[data-m-fixed]').hidden = field('pricing_mode').value !== 'fixed';
        root.querySelector('[data-m-stock-help]').hidden = kind === 'custom';
    };

    // An invoice sells from stock, so only a custom charge can be typed on it.
    document.querySelectorAll('[data-modal-open="manual-line-modal"]').forEach((button) => {
        button.addEventListener('click', () => {
            const allowStock = stockKinds();
            [...field('kind').options].forEach((option) => {
                option.hidden = !allowStock && option.value !== 'custom';
                option.disabled = option.hidden;
            });
            if (!allowStock) field('kind').value = 'custom';
            error.classList.add('is-hidden');
            sync();
        });
    });

    field('kind').addEventListener('change', sync);
    field('pricing_mode').addEventListener('change', sync);
    field('metal_type_id').addEventListener('change', () => {
        const metal = field('metal_type_id').value;
        field('purity_id').innerHTML = `<option value="">${t('Select…')}</option>` + purities
            .filter((p) => String(p.metal_type_id) === metal)
            .map((p) => `<option value="${p.id}">${escapeAttr(p.name)}</option>`)
            .join('');
    });

    root.querySelector('[data-m-add-stone]').addEventListener('click', () => {
        const row = document.createElement('div');
        row.className = 'grid grid-cols-5 gap-2';
        row.innerHTML = `
            <input type="text" maxlength="150" class="input-field col-span-2" data-s="name" placeholder="${t('Stone name')}">
            <input type="number" step="1" min="1" value="1" class="input-field" data-s="quantity" placeholder="${t('Qty')}">
            <input type="number" step="0.001" min="0" class="input-field" data-s="carat" placeholder="${t('Carat')}">
            <input type="number" step="0.01" min="0" class="input-field" data-s="price" placeholder="${t('Price / pc')}">`;
        stonesWrap.appendChild(row);
    });

    root.querySelector('[data-m-save]').addEventListener('click', () => {
        const builders = { jewellery_item: jewelleryLine, loose_stone: stoneLine, custom: customLine };
        const line = builders[field('kind').value]();
        error.classList.toggle('is-hidden', Boolean(line));
        if (!line) return;

        onAdd(line);
        reset();
        root.closest('[role="dialog"]')?.querySelector('[data-modal-close]')?.click();
    });

    function value(name) {
        return field(name).value.trim();
    }

    function selectedText(name) {
        return field(name).selectedOptions[0]?.textContent.trim() || '';
    }

    function jewelleryLine() {
        const name = value('name');
        const weight = parseFloat(value('metal_weight')) || 0;
        const fixed = value('pricing_mode') === 'fixed';
        const fixedPrice = parseFloat(value('fixed_price')) || 0;
        if (!name || weight <= 0 || !value('category_id') || !value('metal_type_id') || !value('purity_id')) return null;
        if (fixed && fixedPrice <= 0) return null;

        const stones = [...stonesWrap.children].map((row) => {
            const get = (key) => row.querySelector(`[data-s="${key}"]`).value.trim();

            return {
                name: get('name'),
                quantity: Math.max(1, parseInt(get('quantity'), 10) || 1),
                carat: get('carat') || null,
                price: get('price') || '0',
            };
        }).filter((stone) => stone.name !== '');
        const stoneGrams = stones.reduce((sum, s) => sum + (Number(s.carat) || 0) * s.quantity * CARAT_TO_GRAMS, 0);
        const purityId = Number(value('purity_id'));

        return {
            line_type: 'jewellery_item',
            is_manual: true,
            manual: {
                name,
                category_id: Number(value('category_id')),
                metal_type_id: Number(value('metal_type_id')),
                purity_id: purityId,
                metal_weight: weight.toFixed(3),
                pricing_mode: fixed ? 'fixed' : 'calculated',
                stones: stones.map(({ price, ...stone }) => stone),
            },
            jewellery_item_id: null,
            stone_id: null,
            item_code_snapshot: 'MANUAL',
            name_snapshot: name,
            category_snapshot: selectedText('category_id'),
            metal_snapshot: selectedText('metal_type_id'),
            purity_snapshot: selectedText('purity_id'),
            purity_id_snapshot: purityId,
            net_weight_snapshot: weight.toFixed(3),
            gross_weight_snapshot: (weight + stoneGrams).toFixed(3),
            quantity: 1,
            pricing_mode: fixed ? 'fixed' : 'calculated',
            fixed_price: fixed ? fixedPrice.toFixed(2) : '0.00',
            gold_rate_applied: rateMap?.[purityId] || '0.00',
            making_charge_type: 'none',
            making_charge_value: '0',
            stones: stones.map((stone) => ({
                stone_name_snapshot: stone.name,
                carat_snapshot: stone.carat || '0',
                quantity: stone.quantity,
                price_per_piece: stone.price,
            })),
        };
    }

    function customLine() {
        const name = value('name');
        const price = parseFloat(value('custom_price')) || 0;
        const quantity = value('custom_qty') === '' ? 1 : Number(value('custom_qty'));
        if (!name || price <= 0 || !Number.isInteger(quantity) || quantity < 1) return null;

        return {
            line_type: 'custom',
            jewellery_item_id: null,
            stone_id: null,
            item_code_snapshot: 'MANUAL',
            name_snapshot: name,
            quantity,
            price_per_piece: price.toFixed(2),
            stones: [],
        };
    }

    function stoneLine() {
        const name = value('name');
        const mode = value('stone_mode');
        const weighed = mode !== 'per_piece';
        const amount = parseFloat(value('amount')) || 0;
        const price = parseFloat(value('price')) || 0;
        if (!name || amount <= 0 || price <= 0) return null;
        if (!weighed && !Number.isInteger(amount)) return null;

        return {
            line_type: 'loose_stone',
            is_manual: true,
            manual: { name, pricing_mode: mode, shape: value('shape') || null, dimension: value('dimension') || null },
            jewellery_item_id: null,
            stone_id: null,
            item_code_snapshot: 'MANUAL',
            name_snapshot: name,
            category_snapshot: value('shape'),
            quantity: weighed ? 1 : amount,
            weighed,
            unit: mode === 'per_carat' ? 'ct' : 'g',
            weight_grams: weighed ? String(amount) : null,
            price_per_piece: price.toFixed(2),
            details: [],
            stones: [],
        };
    }

    function reset() {
        root.querySelectorAll('input').forEach((input) => { input.value = ''; });
        stonesWrap.innerHTML = '';
    }

    sync();
}
