# Decisions

## Ambiguities and inconsistencies in the brief

### 1. "The database must match the file": what about enrolments the file omits?
Active enrolments absent from the file are **suspended** by default. Suspension is reversible;
nothing is deleted. The preview lists them separately, because the required row actions have no
"remove". `--keep-missing` (CLI) or unticking the box (UI) turns this off.

Guards: a person and course mentioned by any row, even a rejected one, is not suspended; if a
row's course is unreadable, none of that person's enrolments are; a file with no valid row
suspends nobody. A row whose email is unreadable cannot be matched to anyone, so the preview
warns about it.

Risk: importing a partial file with the default suspends everyone else. If the institution's
exports are partial, the default should be reversed.

### 2. "Match the file" against "never overwrite with older data"
The second rule wins. An older row is `skip` / `stale_source` even though the database then
differs from the file. A suspension caused by absence does not change `source_updated_at`, so a
row with the same timestamp can reactivate the enrolment.

### 3. `stale_source` is only defined for repeats within a file
The same code is used when a row is older than the stored record. Equal timestamps with
different data are an update.

### 4. A newer timestamp with identical data
Reported as `update`, and the timestamp is stored; otherwise data older than this file but newer
than the stored value could overwrite it later.

### 5. No reason code for an unknown role or status
The set of codes is closed, so these (and over-long values, or a wrong column count) are
`missing_field`: there is no usable value. The message says what was wrong.

### 6. A row with several problems
One code is reported, in this order: `missing_field`, `invalid_email`, `bad_date`,
`ends_before_start`. The message lists all of them.

### 7. "`ok`: the row is valid and is created"
`ok` is also the reason for `update` and `unchanged`; no other code fits.

### 8. Repeated rows
As specified, the first occurrence wins, even if a later one is newer. So if the first is older
than the database and the later one newer, neither is applied. A role conflict takes priority
over duplicate and stale checks.

### 9. Is one person allowed two roles in a course?
No: one enrolment per person and course, since the brief treats two roles in a file as a
conflict. A different role in a later file is an update. (Moodle itself allows several roles.)

### 10. Names belong to people, timestamps to enrolments
Rows for one person can disagree on the name. The most recently updated usable row supplies it
(first row on a tie), and the person keeps their own name timestamp, so an older row for another
course cannot rename them. A name change shows as `update` on the supplying row.

### 11. "Normalise display names"
Unicode NFC, tidy spaces, straight apostrophes, control characters removed. Case is changed only
when the whole name is upper or lower case, so `McDonald` and `van der Berg` survive. Known
limit: `MCDONALD` becomes `Mcdonald` and `VAN DER BERG` becomes `Van Der Berg`. Both name fields
are required, so people with one name are rejected.

### 12. "Store email addresses normalised"
Trimmed and lower-cased. Dots and `+tags` are not folded: that is provider-specific and could
merge two people.

### 13. Local times
`T` or a space, seconds optional, fractions dropped. Offsets and date-only values are
`bad_date`, as are other ISO-8601 forms (`20260301T0900`, week or ordinal dates, `24:00`). A time skipped by daylight saving is `bad_date`; a time that occurs twice means the
first occurrence, so two `source_updated_at` values within that hour can be ordered wrongly.
`ends_at` equal to `starts_at` is allowed.

### 14. "Data is not clean, from several systems"
- Delimiter is detected; BOM accepted; invalid UTF-8 is read as Windows-1252; UTF-16 is refused.
- Blank lines are not reported but do count, so a row number matches the spreadsheet row minus 1.
  A row of empty fields is reported.
- The column count must match the header; shifted columns are not guessed at.
- Unterminated or mismatched quotes that would merge rows reject the **whole file**, because
  merged rows would vanish and their enrolments would look absent. The check is a heuristic: a
  quoted multi-line value with a line that has as many delimiters as a full row is refused.
- Extra columns are ignored, including the sample's `notes` (for example "confirm with
  registrar"). Nothing acts on them.

### 15. The dry-run JSON has no place for suspensions
The shape is kept exact; the suspension count goes to stderr.

### 16. "Rows that need fixing"
`rejects.csv` holds validation failures and role conflicts, not duplicates or stale rows. Values
starting with `= + - @` get a leading apostrophe so a spreadsheet does not run them.

### 17. "Empty database"
A dry run also works before `create-schema`.

## Design

- **The database classifies.** Rows are streamed into a temporary table with `COPY` and
  compared in SQL; results are read back through a cursor. PHP memory does not grow with the
  file. The cost is that the rules in `plan.sql` are SQL, not PHP.
- **One writer at a time.** An apply takes a PostgreSQL advisory lock and classifies inside it,
  so it sees the previous import's result. A second import waits up to two minutes. Parsing
  happens before the lock. Imports are serialised, which is acceptable for a batch job.
- **All or nothing.** Valid rows are applied in one transaction; rejected rows do not block them.
  A file-level or database error applies nothing.
- **Preview then apply.** The web and MCP apply refuse if the plan no longer matches the preview.
  The CLI applies directly; `--dry-run` is its preview.
- **No framework or runtime packages.** The API runs on PHP's built-in server and the MCP
  protocol is implemented by hand (two tools). Fine for this exercise, not for production.

## Not done

Authentication and authorisation, an import history or audit log, a progress indicator for large
uploads, and cancelling a running import.
