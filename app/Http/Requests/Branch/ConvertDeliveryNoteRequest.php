<?php

namespace App\Http\Requests\Branch;

use App\Enums\PaymentMethod;
use App\Http\Requests\Concerns\RejectsAttributionInput;
use App\Models\DeliveryNote;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ConvertDeliveryNoteRequest
 *
 * Payment details taken when a delivery note becomes an invoice.
 */
class ConvertDeliveryNoteRequest extends FormRequest
{
    use RejectsAttributionInput;

    /**
     * User must be allowed to invoice this note.
     */
    public function authorize(): bool
    {
        $note = $this->route('deliveryNote');

        return $note instanceof DeliveryNote
            && ($this->user()?->can('convert', $note) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // The difference (what the note's payment does not cover) is paid now, or left pending.
            'payment_status' => ['nullable', Rule::enum(\App\Enums\PaymentStatus::class)],
            'payment_method' => ['nullable', Rule::enum(PaymentMethod::class)],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            // What each manual line becomes in stock, keyed by line id.
            'resolve' => ['nullable', 'array'],
            'resolve.*.action' => ['nullable', Rule::in(['create', 'attach'])],
            'resolve.*.code' => ['nullable', 'string', 'max:100'],
            'resolve.*.cost_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'resolve.*.stock_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
            // Blank IVA = no IVA on this invoice; recargo is optional.
            'tax_rate_uuid' => ['nullable', 'uuid', Rule::exists('tax_rates', 'uuid')->where('kind', 'iva')->whereNull('deleted_at')],
            'recargo_rate_uuid' => ['nullable', 'uuid', Rule::exists('tax_rates', 'uuid')->where('kind', 'recargo')->whereNull('deleted_at')],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
        ];
    }
}