-- Tabletop exercise (TTX) library.
--
-- A catalog of scenarios an instructor runs live with a class, paced one
-- question at a time, with the room's answers tallied on screen and the
-- reasoning revealed once the question locks.
--
-- Nothing here touches the assessment engine. A quiz is per learner, whole
-- paper, and binary correct; a tabletop is per team, per question paced, and
-- four tier. Bending assessment_options to carry tiers would change a table
-- that live student grades already depend on, so TTX gets its own tables and
-- the existing quizzes keep working exactly as they do today.
--
-- Author: Tim Rice

-- One scenario in the library. Difficulty and min_week are deliberately
-- separate: difficulty is how hard the thinking is, min_week is what the
-- students must already have been taught. A week 2 scenario can be hard and a
-- week 11 scenario can be gentle, so collapsing them into one number would make
-- the catalog filter misleading.
CREATE TABLE IF NOT EXISTS ttx_scenarios (
    id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug             VARCHAR(120) NOT NULL,
    title            VARCHAR(255) NOT NULL,
    summary          VARCHAR(500) NOT NULL,
    difficulty       ENUM('foundational','intermediate','advanced') NOT NULL,
    min_week         TINYINT UNSIGNED NOT NULL DEFAULT 1,
    duration_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 60,
    format           ENUM('micro','standard','extended') NOT NULL DEFAULT 'standard',
    team_size_min    TINYINT UNSIGNED NOT NULL DEFAULT 4,
    team_size_max    TINYINT UNSIGNED NOT NULL DEFAULT 6,
    domains          VARCHAR(255) NOT NULL DEFAULT '',   -- comma separated tags
    briefing_html    LONGTEXT NOT NULL,                  -- student facing scenario
    facilitator_md   LONGTEXT NOT NULL,                  -- instructor only
    closing_html     LONGTEXT NULL,                      -- optional debrief
    status           ENUM('draft','published') NOT NULL DEFAULT 'draft',
    version          VARCHAR(20) NOT NULL DEFAULT '1.0',
    created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ttxs_slug (slug),
    KEY idx_ttxs_pick (status, difficulty, min_week)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- An inject is one beat of the scenario: a new piece of bad news, delivered on
-- its own. hint_ladder holds the escalating prompts a facilitator uses when a
-- room goes quiet, so the guidance travels with the inject instead of living
-- only in a document nobody has open during class.
CREATE TABLE IF NOT EXISTS ttx_injects (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    scenario_id       BIGINT UNSIGNED NOT NULL,
    position          SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    title             VARCHAR(255) NOT NULL,
    body_html         LONGTEXT NOT NULL,
    facilitator_notes LONGTEXT NULL,
    hint_ladder       LONGTEXT NULL,                     -- json array of prompts
    PRIMARY KEY (id),
    UNIQUE KEY uq_ttxi_scenario_pos (scenario_id, position),
    CONSTRAINT fk_ttxi_scenario FOREIGN KEY (scenario_id) REFERENCES ttx_scenarios (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A question hangs off an inject. pick_count is how many options a team must
-- choose, and for a multi it must equal the number of options tiered 'best'.
-- reveal_html is the "why that is the answer" text shown once the question
-- locks, which is the part that turns a poll into teaching.
CREATE TABLE IF NOT EXISTS ttx_questions (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    inject_id   BIGINT UNSIGNED NOT NULL,
    position    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    qtype       ENUM('single','multi','text') NOT NULL,
    prompt      TEXT NOT NULL,
    pick_count  TINYINT UNSIGNED NOT NULL DEFAULT 1,
    reveal_html LONGTEXT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ttxq_inject_pos (inject_id, position),
    CONSTRAINT fk_ttxq_inject FOREIGN KEY (inject_id) REFERENCES ttx_injects (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The heart of the model. Every option carries a tier and its own reason, and
-- all four tiers are shown at the reveal. 'decent' is what makes the exercise
-- worth running: an option that is defensible but not strongest is where the
-- argument happens, and a question with no defensible wrong answer is a weak
-- question.
CREATE TABLE IF NOT EXISTS ttx_options (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    question_id BIGINT UNSIGNED NOT NULL,
    position    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    label       VARCHAR(500) NOT NULL,
    tier        ENUM('best','decent','poor','harmful') NOT NULL,
    rationale   TEXT NOT NULL,
    PRIMARY KEY (id),
    KEY idx_ttxo_question (question_id, position),
    CONSTRAINT fk_ttxo_question FOREIGN KEY (question_id) REFERENCES ttx_questions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One run of one scenario with one cohort. This row IS the pacing state: the
-- instructor console writes current_question_id and phase, and every student
-- browser polls it. Two cohorts can run the same scenario on different nights
-- without interfering, because the state lives here rather than on the lesson.
CREATE TABLE IF NOT EXISTS ttx_runs (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    scenario_id         BIGINT UNSIGNED NOT NULL,
    group_id            BIGINT UNSIGNED NOT NULL,
    course_id           BIGINT UNSIGNED NULL,
    lesson_id           BIGINT UNSIGNED NULL,
    instructor_id       BIGINT UNSIGNED NULL,
    status              ENUM('pending','live','closed') NOT NULL DEFAULT 'pending',
    current_question_id BIGINT UNSIGNED NULL,
    phase               ENUM('answering','revealed') NOT NULL DEFAULT 'answering',
    review_open         TINYINT(1) NOT NULL DEFAULT 0,   -- students may reread with reveals
    started_at          DATETIME NULL,
    ended_at            DATETIME NULL,
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_ttxr_group (group_id, status),
    KEY idx_ttxr_scenario (scenario_id),
    CONSTRAINT fk_ttxr_scenario   FOREIGN KEY (scenario_id)   REFERENCES ttx_scenarios (id)  ON DELETE CASCADE,
    CONSTRAINT fk_ttxr_group      FOREIGN KEY (group_id)      REFERENCES student_groups (id) ON DELETE CASCADE,
    CONSTRAINT fk_ttxr_lesson     FOREIGN KEY (lesson_id)     REFERENCES lessons (id)        ON DELETE SET NULL,
    CONSTRAINT fk_ttxr_instructor FOREIGN KEY (instructor_id) REFERENCES users (id)          ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Breakout teams, created at the start of a run. Deliberately not a roster:
-- a tabletop team is four people who pulled their chairs together for ninety
-- minutes, and making that a managed membership list would be busywork for
-- every cohort.
CREATE TABLE IF NOT EXISTS ttx_run_teams (
    id         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id     BIGINT UNSIGNED NOT NULL,
    label      VARCHAR(80) NOT NULL,
    scribe_id  BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ttxt_run_label (run_id, label),
    CONSTRAINT fk_ttxt_run    FOREIGN KEY (run_id)    REFERENCES ttx_runs (id) ON DELETE CASCADE,
    CONSTRAINT fk_ttxt_scribe FOREIGN KEY (scribe_id) REFERENCES users (id)    ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One answer per team per question. The unique key lets a team change its mind
-- freely while the question is open, and the instructor locking the question is
-- what makes the answer final.
CREATE TABLE IF NOT EXISTS ttx_answers (
    id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    run_id             BIGINT UNSIGNED NOT NULL,
    team_id            BIGINT UNSIGNED NOT NULL,
    question_id        BIGINT UNSIGNED NOT NULL,
    selected_option_ids VARCHAR(255) NULL,               -- comma separated ttx_options.id
    answer_text        TEXT NULL,
    answered_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_ttxa_run_team_q (run_id, team_id, question_id),
    KEY idx_ttxa_question (question_id),
    CONSTRAINT fk_ttxa_run      FOREIGN KEY (run_id)      REFERENCES ttx_runs (id)       ON DELETE CASCADE,
    CONSTRAINT fk_ttxa_team     FOREIGN KEY (team_id)     REFERENCES ttx_run_teams (id)  ON DELETE CASCADE,
    CONSTRAINT fk_ttxa_question FOREIGN KEY (question_id) REFERENCES ttx_questions (id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Which scenario a given cohort sees in a given TTX slot lesson. This is what
-- makes the library dynamic: the course holds a slot, and an administrator
-- fills it per group. Two cohorts that are not in step can be given different
-- scenarios, or the same one a month apart, with nothing duplicated.
CREATE TABLE IF NOT EXISTS ttx_slot_assignments (
    lesson_id   BIGINT UNSIGNED NOT NULL,
    group_id    BIGINT UNSIGNED NOT NULL,
    scenario_id BIGINT UNSIGNED NOT NULL,
    assigned_by BIGINT UNSIGNED NULL,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (lesson_id, group_id),
    KEY idx_ttxsa_scenario (scenario_id),
    CONSTRAINT fk_ttxsa_lesson   FOREIGN KEY (lesson_id)   REFERENCES lessons (id)        ON DELETE CASCADE,
    CONSTRAINT fk_ttxsa_group    FOREIGN KEY (group_id)    REFERENCES student_groups (id) ON DELETE CASCADE,
    CONSTRAINT fk_ttxsa_scenario FOREIGN KEY (scenario_id) REFERENCES ttx_scenarios (id)  ON DELETE CASCADE,
    CONSTRAINT fk_ttxsa_by       FOREIGN KEY (assigned_by) REFERENCES users (id)          ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
