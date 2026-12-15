<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

/** Cleans one row and decides whether it is acceptable. */
final class RowValidator
{
    private const ROLES = ['student', 'teacher', 'assistant'];
    private const STATUSES = ['active', 'suspended'];

    public function __construct(private readonly DateParser $dates = new DateParser())
    {
    }

    public function validate(CsvRow $row): ValidRow|Rejection
    {
        $v = $row->values;

        // A row with extra fields may have shifted columns, so none of its values can be trusted.
        if ($row->problem !== null) {
            return $this->reject($row, Reason::MissingField, $row->problem . '; the row cannot be read reliably');
        }

        // 1. Email format (the brief lists invalid_email first).
        $email = Normaliser::email($v['email']);
        if ($email !== '' && !Normaliser::isValidEmail($email)) {
            return $this->reject($row, Reason::InvalidEmail, "'$email' is not a valid email address");
        }

        // 2. Required fields, and the fixed lists for role and status.
        $firstName = Normaliser::name($v['first_name']);
        $lastName = Normaliser::name($v['last_name']);
        $courseCode = Normaliser::courseCode($v['course_code']);
        $role = Normaliser::keyword($v['role']);
        $status = Normaliser::keyword($v['status']);

        $required = [
            'email' => $email, 'first_name' => $firstName, 'last_name' => $lastName,
            'course_code' => $courseCode, 'role' => $role, 'status' => $status,
            'starts_at' => Normaliser::clean($v['starts_at']), 'ends_at' => Normaliser::clean($v['ends_at']),
            'source_updated_at' => Normaliser::clean($v['source_updated_at']),
        ];
        foreach ($required as $field => $value) {
            if ($value === '') {
                return $this->reject($row, Reason::MissingField, "Required field '$field' is empty");
            }
        }
        if (!in_array($role, self::ROLES, true)) {
            return $this->reject($row, Reason::MissingField, "role '$role' is not one of: " . implode(', ', self::ROLES));
        }
        if (!in_array($status, self::STATUSES, true)) {
            return $this->reject($row, Reason::MissingField, "status '$status' is not one of: " . implode(', ', self::STATUSES));
        }

        // 3. Dates.
        $moments = [];
        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $field) {
            try {
                $moments[$field] = $this->dates->toUtc($v[$field]);
            } catch (\InvalidArgumentException $e) {
                return $this->reject($row, Reason::BadDate, "$field: " . $e->getMessage());
            }
        }

        // 4. Order of dates. Equal is fine; only strictly before is wrong.
        if ($moments['ends_at'] < $moments['starts_at']) {
            return $this->reject($row, Reason::EndsBeforeStart, 'ends_at is earlier than starts_at');
        }

        $notes = Normaliser::text($v['notes'] ?? '');

        return new ValidRow(
            $row->line, $email, $firstName, $lastName, $courseCode, $role, $status,
            $moments['starts_at'], $moments['ends_at'], $moments['source_updated_at'],
            $notes === '' ? null : $notes,
            $this->extraColumns($v),
        );
    }

    /**
     * Values of columns the brief does not know about (other than "notes"), kept so nothing is lost.
     *
     * @param array<string, string> $values
     * @return array<string, string>|null
     */
    private function extraColumns(array $values): ?array
    {
        $known = [...CsvReader::REQUIRED_COLUMNS, 'notes'];
        $extra = [];
        foreach ($values as $column => $value) {
            $clean = Normaliser::clean($value);
            if (!in_array($column, $known, true) && $clean !== '') {
                $extra[$column] = $clean;
            }
        }

        return $extra === [] ? null : $extra;
    }

    private function reject(CsvRow $row, Reason $reason, string $message): Rejection
    {
        return new Rejection($row->line, $reason, $message);
    }
}
