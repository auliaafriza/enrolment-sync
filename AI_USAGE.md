# AI usage

## Where AI helped
Claude (Anthropic) wrote the code, tests and documents from the brief, in
an agent session that could run PHP 8.4 and PostgreSQL 16. The commit history is the order in
which that session built and fixed things.

### My part
I gave the AI the brief and the starter repository, and asked it to check the result against the
brief again, which led to a few small fixes. I ran the application with Docker Compose on my Mac
I use Colima, and had to start it and add the Compose plugin first, then ran the PHP and web
tests in the containers, both passed. I have review every edited the code: the implementation, tests and documents were write by the AI.

## Where the AI output was wrong

**Stray quotes could suspend real people.** The first CSV reader rejected unterminated quotes,
but two stray quotes on different lines still merged rows into one record. The swallowed people
would then look absent from the file and be suspended. It was found in the AI's own review of
the reader. The first fix (reject a multi-line record that has a syntax error or wrong column
count) was also wrong: the new test still failed, because quotes in the same column leave the
column count correct. The reader now also rejects a quoted line that is itself a complete row.
See `ImportTest::testAStrayQuoteCannotSilentlySwallowFollowingRows`.

**Change pairs sent as objects.** The API encoded preview rows with `JSON_FORCE_OBJECT`, which
also turned every `[old, new]` pair into an object and would have broken the UI's table. The
tests passed because none looked inside `changes`. Found on rereading the code; a failing test
was added, then the fix.

**A test that could hang the suite.** When a concurrency test failed, its open transaction
blocked every later test. This showed up when the import lock was removed on purpose to check
that the tests can fail.

## Verification
- In the AI session the PHP tests ran with PHPUnit 9.6 (Ubuntu's package).
- The UI was exercised in headless Chromium against the running API.
- `docker compose up` could not be run in the AI session, which could not pull images. It was run
  afterwards on the author's machine (Colima), where the web UI, the API health check and a
  preview worked. The author then ran the PHP (PHPUnit 11.5) and web tests in those containers;
  both passed.
