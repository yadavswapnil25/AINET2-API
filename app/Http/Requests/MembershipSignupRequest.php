<?php

namespace App\Http\Requests;

use App\Enums\GenderEnum;
use Illuminate\Validation\Rules\Enum;
use Illuminate\Foundation\Http\FormRequest;

class MembershipSignupRequest extends FormRequest
{
    public function authorize()
    {
        return true;
    }

    public function rules()
    {
        return [
            'first_name'        => 'required|string|max:255',
            'last_name'         => 'required_if:membership_type,Individual|string|max:255',
            'age_group'         => 'required_if:membership_type,Individual|string|in:up to 25,26-30,31-35,36-40,41-45,46-50,Over 50',
            'gender'            => ['required_if:membership_type,Individual', 'string', new Enum(GenderEnum::class)],
            'mobile'            => 'required|string|max:20',
            'whatsapp_no'       => 'required|string|max:20',
            'email'             => 'required|email|unique:users,email',
            'pin'               => 'sometimes|string|max:10',
            'address'           => 'required|string|max:500',
            'state'             => 'sometimes|string|max:100',
            'district'          => 'sometimes|string|max:100',
            'teaching_exp'      => 'required_if:membership_type,Individual|integer|min:0',
            'qualification'     => ['sometimes', 'nullable', 'array'],
            'qualification.*'   => ['string', 'max:255'],
            'area_of_work'      =>  ['required_if:membership_type,Individual', 'array', 'min:1'],
            'area_of_work.*'    => ['string'],
            'other_area_of_work' => ['sometimes', 'nullable', 'string', 'max:255'],
            'password'          => 'required|string|min:6|confirmed',
            'membership_type'   => 'required|in:Individual,Institutional',
            'membership_plan'   => 'required|in:Annual,LongTerm,Overseas',
            'has_member_any'=>['sometimes','nullable', 'boolean'],
            'name_association'=>['nullable','string'],
            'expectation'=>['nullable','string'],
            'has_newsletter'=>['sometimes','nullable', 'boolean'],
            'title'=>['nullable','string'],
            // The users columns for these are VARCHAR(255); longer text would fail the whole signup.
            'address_institution'=>['nullable','string','max:255'],
            'name_institution'=>['nullable','string','max:255'],
            'type_institution'=>['nullable','string','max:255'],
            'other_institution'=>['nullable','string','max:255'],
            'contact_person'=>['nullable','string','max:255'],
            'emailperson'=>['nullable','email'],
            'mobileperson'=>['nullable','string'],
            'collaborate'=>['nullable','nullable','boolean'],
        ];
    }
}
