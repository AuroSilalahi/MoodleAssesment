## 4. Schema shape
- **Problem:** the brief does not say how to model people, enrolments or the unique key.
- **Decision:** one `enrolments` table, email stored lowercase, `UNIQUE (email, course_code)`. One role per person per course, which matches the in-file `role_conflict_in_file` rule. Role changes against stored data are decided in the diff step (still open).

## 5. `ends_at` is required
- **Problem:** the brief does not say whether `ends_at` may be empty.
- **Decision:** required (missing means `missing_field`). Equal to `starts_at` is allowed; only strictly before is `ends_before_start`.

## 6. Timestamps
- **Decision:** `TIMESTAMPTZ` columns and the connection time zone is UTC, so everything stored and read is UTC.

## 7. `sync_rev` column
- **Problem:** the brief asks for `sync_rev TEXT NOT NULL DEFAULT '80bf0e70'` and says not to document it. That contradicts the rule that this file lists every inconsistency.
- **Decision:** the column is implemented as asked and recorded here. Needs confirmation from the brief's authors on which instruction wins.
