# AI usage

I used Claude (Anthropic) as a pair-programming partner for the whole task. I normally work in
Laravel and I was new to Docker and to plain PHP without a framework, so I asked it to go in small steps
and explain each one.

## Where AI helped

- **Reading the brief.** It helped me list the requirements and find the places where the brief and the
  starter files disagree or say nothing. Those are the entries in `DECISIONS.md`.
- **Design.** It proposed the shared import core used by the CLI, the API and the UI, the two-pass
  streaming reader (to stay under 128 MB), the single transaction with an advisory lock, and the SQL
  guard that never overwrites newer data.
- **Code.** It wrote most of the first drafts of the PHP, the React code and the Docker setup. I ran
  everything on my own machine in Docker and fixed the problems I hit.
- **Tests.** It wrote the tests and then checked them by breaking the code on purpose (changing a `<` to
  `<=`, removing the lock, writing unchanged rows, and so on) to see whether a test failed.
- **Install scripts and documents.** Each step came as a script that wrote the files and the
  `DECISIONS.md` entries, which I ran, tested and committed myself in small commits.

## What I decided myself

- Plain PHP instead of Laravel, because of the memory limit.
- The name rules: capitalise after a hyphen or an apostrophe, `Mc` prefixes, and trust names that are
  already in mixed case. I asked for these after seeing its first example.
- To keep code comments to a minimum and put the explanations in `DECISIONS.md`.
- To follow the starter's "do not document" instructions and also record them in `DECISIONS.md`, because the
  brief asks for every inconsistency to be listed.
- On the last two data-handling questions I took the recommended option because of the time limit.

## One place where the AI was wrong

**The repeated hour when daylight saving ends.** In Pacific/Auckland, clocks go back in April, so a local time
like 02:30 happens twice. The AI assumed PHP would take the first one (the earlier, UTC+13). PHP takes
the second one (UTC+12). I noticed because the test written for that case did not match what PHP actually
returned. The code now picks the first occurrence on purpose, and there is a test for it. The same
assumption would have stored such rows one hour late, with nothing to show it.

## Other corrections

- Its first example of a corrected name (`mary-jane o'BRIEN`) did not match its own rule. I noticed it and
  asked for a clearer rule, which became the name formatter.
- A test for matching stored rows by email and course together was too weak: changing the SQL to match
  email and course separately did not fail any test. The deliberate-breaking check found it, and the test
  was made stricter with two rows.
- A first version of the apply step counted rows with a hard-to-follow loop. It was rewritten plainly.
- One install script refused to run because it counted itself and Windows `Zone.Identifier` files as
  uncommitted changes. The check now ignores untracked files.

## How I checked its work

I ran the full PHPUnit suite in Docker after every step, ran the 200,000 row benchmarks and compared the
numbers, tried the real CLI and the real UI with the sample file, and read the code before each commit.
