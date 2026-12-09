<?php

const PHONE_FIELDS = [
    'contact_number'           => 'Contact number',
    'student_contact_number'   => 'Student contact number',
    'father_contact_number'    => "Father's contact number",
    'mother_contact_number'    => "Mother's contact number",
    'guardian_contact_number'  => "Guardian's contact number",
    'parent_contact'           => 'Primary contact number',
    'parent_guardian_contact'  => 'Parent or guardian contact number',
    'emergency_contact_number' => 'Emergency contact number',
];

const EMAIL_FIELDS = [
    'email'                 => 'Email address',
    'student_email'         => 'Student email',
    'parent_email'          => 'Parent or guardian email',
    'parent_guardian_email' => 'Parent or guardian email',
];

function normalizePhone(?string $number): string
{
    $digits = preg_replace('/[\s\-().]/', '', (string)$number);
    if (preg_match('/^\+?639\d{9}$/', $digits)) {
        $digits = '0' . substr($digits, -10);
    }
    return $digits;
}

function validPhone(?string $number): bool
{
    return (bool)preg_match('/^09\d{9}$/', normalizePhone($number));
}

function validEmailAddress(?string $email): bool
{
    $email = trim((string)$email);
    return $email !== ''
        && mb_strlen($email) <= 120
        && filter_var($email, FILTER_VALIDATE_EMAIL) !== false
        && (bool)preg_match('/@[^@\s]+\.[A-Za-z]{2,}$/', $email);
}

function validLrnNumber(?string $lrn): bool
{
    return (bool)preg_match('/^\d{12}$/', (string)$lrn);
}

function validEmployeeNumber(?string $number): bool
{
    return (bool)preg_match('/^\d{7}$/', (string)$number);
}

function normalizeBirthReference(?string $value): string
{
    return strtoupper(preg_replace('/[\s\-]/', '', (string)$value));
}

function validBirthReference(?string $value): bool
{
    return (bool)preg_match('/^[A-Z0-9]{14}$/', normalizeBirthReference($value));
}

function validatePersonalFields(array $data): array
{
    foreach (PHONE_FIELDS as $field => $label) {
        if (!array_key_exists($field, $data) || $data[$field] === null || trim((string)$data[$field]) === '') {
            continue;
        }
        if (!validPhone($data[$field])) {
            throw new InvalidArgumentException($label . ' must be 11 digits starting with 09 (for example 09171234567).');
        }
        $data[$field] = normalizePhone($data[$field]);
    }

    foreach (EMAIL_FIELDS as $field => $label) {
        if (!array_key_exists($field, $data) || $data[$field] === null || trim((string)$data[$field]) === '') {
            continue;
        }
        if (!validEmailAddress($data[$field])) {
            throw new InvalidArgumentException($label . ' must be a valid email address, such as name@example.com.');
        }
        $data[$field] = trim((string)$data[$field]);
    }

    if (isset($data['student_lrn']) && !validLrnNumber($data['student_lrn'])) {
        throw new InvalidArgumentException('The LRN must be exactly 12 digits.');
    }

    if (isset($data['employee_number']) && !validEmployeeNumber($data['employee_number'])) {
        throw new InvalidArgumentException('The employee number must be exactly 7 digits.');
    }

    if (isset($data['psa_birth_certificate_no']) && trim((string)$data['psa_birth_certificate_no']) !== '') {
        if (!validBirthReference($data['psa_birth_certificate_no'])) {
            throw new InvalidArgumentException('The PSA Birth Reference Number (BReN) must be exactly 14 letters or digits.');
        }
        $data['psa_birth_certificate_no'] = normalizeBirthReference($data['psa_birth_certificate_no']);
    }

    return $data;
}
