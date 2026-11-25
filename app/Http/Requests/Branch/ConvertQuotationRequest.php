<?php

namespace App\Http\Requests\Branch;

use App\Enums\PaymentMethod;
use App\Http\Requests\Concerns\RejectsAttributionInput;
use App\Models\Quotation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * ConvertQuotationRequest
 *
 * Validates payment details when converting a quotation to an invoice.
 */
class ConvertQuotationRequest extends FormRequest
{
    use RejectsAttributionInput;

    /**
     * User must be allowed to convert this quotation.
     */
    public function authorize(): bool
    {
        $quotation = $this->route('quotation');

        return $quotation instanceof Quotation
            && ($this->user()?->can('convert', $quotation) ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Pending until the payment is recorded; "paid" needs the method.
            'payment_status' => ['nullable', Rule::enum(\App\Enums\PaymentStatus::class)],
            'payment_method' => ['required_unless:payment_status,pending', 'nullable', Rule::enum(PaymentMethod::class)],
            'payment_reference' => ['nullable', 'string', 'max:100'],
            // What each manual line becomes in stock, keyed by line id.
            'resolve' => ['nullable', 'array'],
            'resolve.*.action' => ['nullable', Rule::in(['create', 'attach'])],
            'resolve.*.code' => ['nullable', 'string', 'max:100'],
            'resolve.*.cost_price' => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'resolve.*.stock_amount' => ['nullable', 'numeric', 'min:0', 'max:9999999'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'payment_method.required' => __('Select a payment method.'),
        ];
    }
}
