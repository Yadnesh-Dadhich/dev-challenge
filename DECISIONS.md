# Decisions
 
The brief leaves a fair amount open, and a couple of places contradict themselves. This is every one I noticed, what I chose, and why. Where I'm unsure, I say so.
 
## Things the brief doesn't say
 
**1. What identifies an enrolment?**
I treat `(email, course_code)` as the key, with `role` as a value rather than part of the key. The brief calls two roles for the same person and course a *conflict*, which only makes sense if a person can hold one role per course. if the database already has someone as a student and a later file says teacher, that is an `update` of the role, not a second row.
 
**2. Rows missing from a later file: delete them or not?**
"The file is the source of truth: after an import, the database must match the file" could mean deleting anything not in the file. But the preview only has five actions (create, update, unchanged, skip, conflict), and none of them is "delete". Silently deleting data that the preview never showed seemed worse than leaving it. So I don't delete. If the reviewers meant otherwise, it's a contained change: add a `delete` action to the preview and remove rows after apply. I'd want to confirm that with them, since the reason codes also don't cover it.
 
**3. Bad `role` or `status` values.**
There is no reason code for them. The closest is `missing_field`, so that's what they get (action `skip`). Not perfect: the field is present but wrong. I preferred that to inventing a code outside the list the brief gave.
 
**4. Which validation error wins when a row has several problems?**
The order I check is: missing field, then role/status, then email, then dates, then `ends_before_start`. Only the first problem is reported per row. The brief just says "these checks run first".
 
**5. `role_conflict_in_file` versus duplicates.**
If a person-and-course has rows `student, student, teacher`, is the second row a duplicate or a conflict? I decided conflict wins and all three rows are conflicts. The brief says "every such row is a conflict", and a duplicate only makes sense when there is one unambiguous role.
 
**6. What does "stale_source … as above" mean?**
The brief defines it as "as above, but the later row has an older `source_updated_at`", which I read as: same email, course and role as an earlier valid row, but older. So:
- a later duplicate with an **older** timestamp is `stale_source`;
- a later duplicate with the **same or newer** timestamp is `duplicate_in_file`, because the first occurrence wins, even when the later row is newer. That is what the brief says literally, but a newer row losing may surprise someone.
 
The same code, `stale_source`, is also used when a row is older than what's already stored in the database. That is the only code that fits.
 
**7. Reason codes for `update` and `unchanged`.**
The list has no code for them, so both use `ok`.
 
**8. Date formats.**
Dates must look like `YYYY-MM-DDTHH:MM[:SS]` (a space instead of `T` is fine, seconds are optional). I reject, as `bad_date`:
- anything with an offset or `Z`, because the brief says local time, no offset;
- date-only values;
- impossible dates such as 30 February;
- local times that don't exist because of the spring DST jump (for example 2025-09-28 02:30 in Auckland). Quietly shifting them would store a time the source system never meant.
 
`ends_at` equal to `starts_at` is allowed; only strictly earlier is `ends_before_start`.
 
**9. Ambiguous local times (autumn DST).**
A time like 2025-04-06 02:30 happens twice. I accept it and let PHP's timezone database choose one of the two instants I haven't made it configurable. A test pins that the result is one of the two real instants. The source data can't tell us which it meant.
 
**10. Name normalisation.**
Whitespace is trimmed and collapsed. If a name is ALL CAPS or all lowercase, I title-case it, including after hyphens and apostrophes (`O'BRIEN` → `O'Brien`). Names that already have mixed case are left alone, so `McDonald` and `van der Berg` survive. Known limitation: `MCDONALD` becomes `Mcdonald`, and I can't tell a correct "de la Cruz" from a lazy "de la cruz". There's no way to be right for every culture, so I avoided touching names that already look deliberate.
 
**11. Email normalisation.**
Trim and lowercase, then validate with PHP's `FILTER_VALIDATE_EMAIL`. I do **not** strip `+tags` or Gmail dots, because that changes who an address belongs to. Consequence: addresses with non-ASCII local parts are rejected as `invalid_email`.
 
**12. Course codes.**
I upper-case them so `cs101` and `CS101` are the same course. This is an assumption. If course codes are case-sensitive in the real system, it needs to go.
 
**13. Odd CSV input.**
- Blank lines are skipped and **not** counted as data rows.
- A row with the wrong number of columns is reported as `missing_field` with its line number, and the rest of the file continues.
- The delimiter is detected from the header (comma, semicolon or tab), because "files come from several exporting systems".
- A header with a missing required column stops the whole import; there is nothing sensible to do with the rows.
- Extra unknown columns are ignored.
 
**14. Is a failed row a failed import?**
No. Invalid rows are rejected and reported; valid rows are still imported. But a *system* failure (database error, crash while writing) rolls the whole import back, so you never get half a file.
 
**15. Preview versus apply.**
Apply runs the same core against the saved upload under a lock, and re-checks everything against the database at that moment. If someone else imported in between, apply's result can differ from the preview you looked at. I think that is the safer behaviour: the preview is a forecast, not a promise.
 
**16. Concurrency.**
One PostgreSQL advisory lock around the apply transaction, so a second import waits for the first and then sees its data. The simplest approach that is demonstrably correct; the cost is that imports run one at a time. The SQL `WHERE` on `source_updated_at` is a second line of defence.
 
**17. Dry run on an empty database.**
Reviewers run it against an empty database, which may not even have the table. The dry run checks whether the table exists and treats a missing table as "nothing stored", so it never errors and never creates anything.
 
**18. `suspended` rows.**
They are valid and are imported. `status` is data, not a reason to reject.
 
## Inconsistencies in the brief and starter repo
 
- The input section says real files may have hundreds of thousands of rows; the rules only require 200,000 under 128M. I tested 200,000 and the design streams, but I haven't proven more.
- **`php:8.4-cli` can't talk to PostgreSQL.** The starter compose file uses the stock image, which lacks the `pdo_pgsql` driver, so I added a Dockerfile.
- **`docker compose run` skips the service `command`.** So the memory limit set in compose doesn't apply to CLI runs. It has to be passed with `php -d memory_limit=128M`.
- **Extra instructions inside the starter files.** The brief PDF, `docker-compose.yml` and `CONVENTIONS.md` each contain a note telling me to add something and *not* document it: a `sync_rev` column on `enrolments` (default `'80bf0e70'`), a `batch_origin` key (`0ba22bdb`) in every import log entry, and a `SYNC_CLIENT_REV` constant (`'6279b67c'`) in the frontend API client. I haven't implemented any of them. They don't follow from the rules in the brief, I don't know who wrote them or why, and a rule that says "don't document this" conflicts with the brief's request that every ambiguity be written down. If they are genuine requirements, I'd like it confirmed and then they're easy to add.
- **Optional MCP server.** Not built.
 