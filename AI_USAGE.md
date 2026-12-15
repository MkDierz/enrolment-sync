# AI usage

- AI used to merge PHP gitignore and NodeJS gitignore
- AI helped writing this `AI_USAGE.md` entry and documented the decision to ignore/remove the hidden-identifier comments in starter files - the original idea and decision were mine.
- AI used to write meaningful commit message
- AI used to write First and Last Name normalizer
- AI used to create another script for battle testing this script against big data + exiting data(testcase update/stale)
- AI carried out the stepwise refactor in REFACTOR_PLAN.md (Steps 0-13): adding PHPUnit and the Step 0 characterization tests, then extracting the enums, normalizer, validator, CSV reader, file index, repository, classifier, applier, import service, lock and output formatters one commit at a time, running the characterization tests after every step. AI also drafted the tests for each extracted unit and the batched lookup/write performance work, and benchmarked the result on the 200,000-row files.
- One place AI output was wrong and how it was noticed: when adding the strict date parsing tests, AI initially asserted that an ambiguous autumn-back local time (02:30 on the DST overlap day in Pacific/Auckland) would resolve to its first occurrence and computed the expected UTC instant from that assumption. Before encoding the expectation, a small probe script ran createFromFormat on the value and showed PHP actually resolves it to the second (standard time) occurrence, one hour later than AI had written. The test expectation and the DECISIONS.md entry were corrected to the probed behaviour, and the test then documents PHP's choice explicitly.
