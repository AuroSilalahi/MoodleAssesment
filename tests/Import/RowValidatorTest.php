<?php

declare(strict_types=1);

namespace EnrolmentSync\Tests\Import;

use EnrolmentSync\Import\CsvReader;
use EnrolmentSync\Import\CsvRow;
use EnrolmentSync\Import\Reason;
use EnrolmentSync\Import\Rejection;
use EnrolmentSync\Import\RowValidator;
use EnrolmentSync\Import\ValidRow;
use PHPUnit\Framework\TestCase;

final class RowValidatorTest extends TestCase
{
    private const VALID = [
        'email' => 'a@example.com', 'first_name' => 'Ann', 'last_name' => 'Lee',
        'course_code' => 'CS101', 'role' => 'student',
        'starts_at' => '2026-03-11T09:00:00', 'ends_at' => '2026-11-11T17:00:00',
        'status' => 'active', 'source_updated_at' => '2026-02-11T08:00:00',
    ];

    /** @param array<string, string> $changes */
    private function validate(array $changes = [], ?string $problem = null): ValidRow|Rejection
    {
        return (new RowValidator())->validate(new CsvRow(1, [...self::VALID, ...$changes], $problem));
    }

    /** @param array<string, string> $changes */
    private function reasonFor(array $changes): ?Reason
    {
        $result = $this->validate($changes);

        return $result instanceof Rejection ? $result->reason : null;
    }

    public function testAGoodRowIsCleanedAndConvertedToUtc(): void
    {
        $row = $this->validate([
            'email' => '  ANN@Example.COM ', 'first_name' => ' ann ', 'last_name' => 'LEE',
            'course_code' => ' cs101', 'role' => 'Student ', 'status' => 'ACTIVE',
        ]);

        self::assertInstanceOf(ValidRow::class, $row);
        self::assertSame('ann@example.com', $row->email);
        self::assertSame('Ann', $row->firstName);
        self::assertSame('Lee', $row->lastName);
        self::assertSame('CS101', $row->courseCode);
        self::assertSame('student', $row->role);
        self::assertSame('active', $row->status);
        self::assertSame('2026-03-10 20:00:00', $row->startsAt->format('Y-m-d H:i:s'));
        self::assertNull($row->notes);
        self::assertNull($row->extra);
    }

    public function testInvalidEmail(): void
    {
        self::assertSame(Reason::InvalidEmail, $this->reasonFor(['email' => 'john@example.com@example.com']));
    }

    public function testEmptyRequiredFieldsAreMissingField(): void
    {
        foreach (['email', 'first_name', 'last_name', 'course_code', 'role', 'status', 'starts_at', 'ends_at', 'source_updated_at'] as $field) {
            self::assertSame(Reason::MissingField, $this->reasonFor([$field => '  ']), $field);
        }
    }

    public function testUnknownRoleOrStatusIsMissingFieldWithAClearMessage(): void
    {
        foreach (['role' => 'professor', 'status' => 'inactive'] as $field => $value) {
            $result = $this->validate([$field => $value]);
            self::assertInstanceOf(Rejection::class, $result);
            self::assertSame(Reason::MissingField, $result->reason);
            self::assertStringContainsString($value, $result->message);
        }
    }

    public function testBadDates(): void
    {
        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $field) {
            self::assertSame(Reason::BadDate, $this->reasonFor([$field => '11/03/2026']), $field);
        }
        self::assertSame(Reason::BadDate, $this->reasonFor(['starts_at' => '2026-09-27T02:30:00']));
    }

    public function testEndsBeforeStartButEqualIsAllowed(): void
    {
        self::assertSame(Reason::EndsBeforeStart, $this->reasonFor(['ends_at' => '2026-03-11T08:59:59']));
        self::assertNull($this->reasonFor(['ends_at' => '2026-03-11T09:00:00']));
    }

    public function testChecksRunInTheOrderOfTheBrief(): void
    {
        // Bad email AND empty last name: invalid_email is listed first in the brief.
        self::assertSame(Reason::InvalidEmail, $this->reasonFor(['email' => 'nope@@x', 'last_name' => '']));
        // Missing field AND bad date: missing_field comes first.
        self::assertSame(Reason::MissingField, $this->reasonFor(['last_name' => '', 'starts_at' => 'x']));
        // Bad date AND ends before start cannot both be checked: bad_date wins.
        self::assertSame(Reason::BadDate, $this->reasonFor(['starts_at' => 'x', 'ends_at' => '2000-01-01T00:00:00']));
    }

    public function testRowWithTooManyFieldsIsRejected(): void
    {
        $result = $this->validate([], 'Row has 11 fields but the header has 10');

        self::assertInstanceOf(Rejection::class, $result);
        self::assertSame(Reason::MissingField, $result->reason);
    }

    public function testNotesAndUnknownColumnsAreKept(): void
    {
        $row = $this->validate(['notes' => ' Transferred ', 'campus' => ' B ', 'blank' => '']);

        self::assertInstanceOf(ValidRow::class, $row);
        self::assertSame('Transferred', $row->notes);
        self::assertSame(['campus' => 'B'], $row->extra);
    }

    public function testTheSampleFile(): void
    {
        $validator = new RowValidator();
        $valid = [];
        $rejected = [];

        foreach ((new CsvReader(__DIR__ . '/../../sample/enrolments_sample.csv'))->rows() as $csvRow) {
            $result = $validator->validate($csvRow);
            if ($result instanceof Rejection) {
                $rejected[$result->line] = $result->reason;
            } else {
                $valid[$result->line] = $result;
            }
        }

        self::assertSame([5 => Reason::InvalidEmail, 10 => Reason::MissingField], $rejected);
        self::assertCount(34, $valid);
        // Lines 15 and 16 only look like the same person after cleaning:
        self::assertSame($valid[15]->email, $valid[16]->email);
        self::assertSame($valid[15]->courseCode, $valid[16]->courseCode);
        self::assertNotSame($valid[15]->role, $valid[16]->role);
        self::assertSame('Sofia', $valid[13]->firstName);
        self::assertSame("O'Brien", $valid[13]->lastName);
        self::assertSame('Transferred from campus B; confirm with registrar.', $valid[20]->notes);
    }
}
