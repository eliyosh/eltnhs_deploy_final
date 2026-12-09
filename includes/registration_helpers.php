<?php

const STUDENT_COLUMNS = [
    'psa_birth_certificate_no', 'last_name', 'first_name', 'middle_name', 'extension_name',
    'birth_date', 'sex', 'place_of_birth', 'religion', 'mother_tongue',
    'is_ip_member', 'is_4ps_beneficiary',
    'current_house_no', 'current_street_sitio', 'current_barangay', 'current_municipality',
    'current_province', 'current_zip_code', 'permanent_same_as_current',
    'permanent_house_no', 'permanent_street_sitio', 'permanent_barangay', 'permanent_municipality',
    'permanent_province', 'permanent_zip_code',
    'father_first_name', 'father_middle_name', 'father_last_name', 'father_contact_number',
    'mother_maiden_first_name', 'mother_maiden_middle_name', 'mother_maiden_last_name', 'mother_contact_number',
    'guardian_first_name', 'guardian_middle_name', 'guardian_last_name', 'guardian_contact_number',
    'student_email', 'student_contact_number',
    'parent_guardian_name', 'parent_guardian_relationship', 'parent_guardian_contact', 'parent_guardian_email',
    'previous_school', 'last_grade_completed', 'last_school_year_attended',
    'health_conditions', 'current_medications', 'special_medical_concerns',
    'emergency_contact_name', 'emergency_contact_relationship', 'emergency_contact_number',
];

const APPLICATION_KEY_FOR = [
    'health_conditions'            => 'medical_conditions',
    'parent_guardian_name'         => 'parent_name',
    'parent_guardian_relationship' => 'parent_relationship',
    'parent_guardian_contact'      => 'parent_contact',
    'parent_guardian_email'        => 'parent_email',
];

const HIDDEN_DATA_KEYS = [
    'privacy_consent', 'privacy_consent_signed_by', 'privacy_consent_signer_role',
    'privacy_consent_signed_at', 'guidance_interview_required',
];

function studentValuesFrom(array $data): array
{
    $sameAddress = array_key_exists('permanent_same_as_current', $data)
        ? !empty($data['permanent_same_as_current'])
        : true;

    $values = [];
    foreach (STUDENT_COLUMNS as $column) {
        $value = $data[APPLICATION_KEY_FOR[$column] ?? $column] ?? null;

        if ($sameAddress && str_starts_with($column, 'permanent_') && $column !== 'permanent_same_as_current') {
            $value = $data['current_' . substr($column, 10)] ?? null;
        }
        if (in_array($column, ['is_ip_member', 'is_4ps_beneficiary'], true)) {
            $value = !empty($value) && $value !== 'No' ? 1 : 0;
        }
        if ($column === 'permanent_same_as_current') {
            $value = $sameAddress ? 1 : 0;
        }

        $values[$column] = $value === '' ? null : $value;
    }

    return $values;
}
