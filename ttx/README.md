# Tabletop exercise library

Scenario source for the live, instructor paced tabletop exercises.  The files
here are the source of truth; the database is a projection of them.

See `DESIGN.md` for why the library works the way it does.

## Layout

```
ttx/
  DESIGN.md                     the design, and the reasoning behind it
  scenarios/<slug>/
    scenario.json               metadata, injects, questions, options, tiers
    briefing.html               student facing scenario text
    facilitator.md              instructor only, never published
  scripts/
    validate_ttx.php            house style, structure, and pedagogy checks
    load_ttx.php                idempotent import into the ttx_* tables
```

The schema lives with the other migrations, at
`src/web/sql_updates/1.0.75_ttx_library.sql`, so the entrypoint applies it like
any other.  There is deliberately no second copy here.

The runtime that plays a scenario is in `src/web`: `TtxService`, the console at
`includes/partials/admin/groups-report-ttx.php`, and the student page at
`lessons/ttx.php`.

## Authoring a scenario

One directory per scenario, named for its slug, and the slug in `scenario.json`
must match the directory name.

Write the prose to the house rules: 10th grade US English, no em-dashes, two
spaces after a sentence, clean semantic HTML with no classes and no inline
styles.  The validator enforces all of it, so run it early and often.

Every option carries a tier and its own reason:

| Tier | Meaning |
|---|---|
| `best` | What a good analyst does, at this hour, with this information |
| `decent` | Defensible.  Not the strongest, but nobody would fire you |
| `poor` | Wrong here, though you can see how someone got there |
| `harmful` | Actively makes the situation worse |

`pick_count` must equal the number of `best` options.  A question with no
`decent` option earns a warning, because a question whose wrong answers are all
obviously wrong produces no argument, and the argument is the exercise.

`min_week` is the knowledge floor, not the difficulty.  They are separate axes
on purpose: a week 2 scenario can be hard and a week 11 scenario can be gentle.
The validator warns when the prose leans on a concept taught after `min_week`.

## Validating

Runs anywhere PHP is available.  No database needed.

```
docker cp ttx lms:/tmp/ttx
docker exec lms php /tmp/ttx/scripts/validate_ttx.php            # everything
docker exec lms php /tmp/ttx/scripts/validate_ttx.php <slug>     # one
```

Exits non-zero on any error, so it can gate a load.

## Loading

The scenarios ship inside the image at `/opt/ttx`, so on a deployed container
there is nothing to copy and the loader runs where it stands:

```
docker exec lms php /opt/ttx/scripts/load_ttx.php <slug>
docker exec lms php /opt/ttx/scripts/load_ttx.php <slug> --dry-run
```

That is also how a brand new deployment gets its catalog: the code, the schema,
and the scenarios all arrive together, and loading them is one command per
scenario rather than a content migration.

To load an edit you have not rebuilt yet, copy the working tree in and run that
copy instead:

```
docker cp ttx lms:/tmp/ttx
docker exec lms php /tmp/ttx/scripts/load_ttx.php <slug>
```

The loader brings up the service layer itself when `/tmp/cli_boot.php` is
absent, so unlike the `load_chapterN.php` scripts it needs nothing copied in
first.  If that file does exist it is used, which keeps behaviour identical on a
machine set up the old way.

Loading validates first and refuses to write anything that fails.

## Reloading is safe, and why

The load is an upsert keyed on position, never a delete and rebuild, because
`ttx_answers` references `ttx_questions` with `ON DELETE CASCADE`.  Dropping a
scenario's questions to reload it would silently delete the answers of every
cohort that ever ran it.

Injects and questions are matched by position and updated in place, so their ids
survive a reload and past runs keep their history.  Options carry no inbound
foreign key, so they are replaced outright and the file stays the single source
of truth for wording.

A question or inject that has disappeared from the file but already holds
answers is reported and left alone:

```
KEPT stale inject 1 id=1 because it holds 1 answer(s)
```

## Publishing

`status` in `scenario.json` controls whether a scenario appears in the
instructor picker.  Change it there and reload.  Do not set it with SQL: the
loader syncs the column from the file, so a direct database change is reverted
the next time anybody reloads.
