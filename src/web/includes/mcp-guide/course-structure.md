# Course structure

A course is made of **chapters**, and each chapter holds **lessons** in order.

- **Title:** short and specific, 3 to 200 characters.
- **Summary:** one or two sentences shown on the course card, 500 characters at
  most.
- **Description:** plain text for the course page. No HTML.
- A good chapter has one clear goal and 3 to 8 lessons.
- End each chapter with a quiz that checks that chapter's goal.
- Put new ideas in a text lesson before the lesson that tests them.
- An **exam** is a graded test with optional time limit. A **quiz** is a
  practice check and is never timed. A **survey** has no right answers. An
  **assignment** is written work that a person grades.

## Settings for quiz and exam lessons (`settings` argument)

| Setting | Meaning | Default |
|---|---|---|
| `pass_score` | Percent needed to pass, 0 to 100 | 70 |
| `attempts_allowed` | 0 means unlimited | 0 |
| `show_correct` | Show the right answers after submitting | true |
| `shuffle` | Shuffle question order | false |
| `questions_to_ask` | Ask this many, picked from the list. 0 means all | 0 |
| `one_per_page` | One question at a time | false |
| `time_limit_minutes` | Exams only. 0 means no limit | 0 |

Assignment settings: `attempts_allowed` (default 1), `allow_file` (default
false). Survey setting: `description`.
