<?php

namespace App\Http\Requests;

use App\Models\Drf;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use App\Traits\FailedValidationResponseTrait;

class StoreDrfRequest extends FormRequest
{
    use FailedValidationResponseTrait;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'member' => 'required|string',
            'membership_id' => 'nullable|string',
            'name' => 'required|string',
            'gender' => 'required|string',
            'age' => 'required|string',
            'institution' => 'required|string',
            'address' => 'required|string',
            'city' => 'required|string',
            'pincode' => 'required|string',
            'state' => 'required|string',
            'country_code' => 'required|string',
            'phone_no' => 'required|string',
            'email' => 'required|email',
            'areas' => 'nullable|array',
            'areas.*' => 'string',
            'areas_of_interest' => 'nullable|string',
            'other' => 'nullable|string',
            'experience' => 'required|string',
            'conference' => 'required|string',
            'types' => 'nullable|array',
            'types.*' => ['string', Rule::in(array_merge(Drf::PRESENTATION_TYPES, Drf::LEGACY_PRESENTATION_TYPES))],
            'you_are_register_as' =>'required|string',
            'pre_title'=>'required|string'
        ];
    }
}



