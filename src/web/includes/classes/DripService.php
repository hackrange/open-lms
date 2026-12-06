<?php
/**
 * Drip release: chapters unlock a number of days after a learner gains access.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class DripService
{
    /**
     * When a chapter unlocks (UTC), or null when there is no anchor and it is
     * simply available. drip_days 0 means "opens at the anchor", not "always open".
     */
    public static function unlockAt(array $chapter, ?string $accessSince): ?string
    {
        $days = max(0, (int) ($chapter['drip_days'] ?? 0));
        if ($accessSince === null) {
            return null;
        }
        // gmdate, not date: the result is read back as UTC.
        $since = Database::epoch($accessSince);
        return $since === null ? null : gmdate('Y-m-d H:i:s', $since + $days * 86400);
    }

    public static function isUnlocked(array $chapter, ?string $accessSince): bool
    {
        $at = self::unlockAt($chapter, $accessSince);
        return $at === null || (Database::epoch($at) ?? 0) <= time();
    }

    /**
     * Unlock status for every chapter in a course, for one learner. "held"
     * marks a chapter an instructor is keeping shut.
     *
     * @return array<int, array{unlocked: bool, unlock_at: ?string, held: bool}>
     */
    public static function chapterStatus(int $userId, int $courseId): array
    {
        // Precedence: per-learner exemption, then a hold, then an early
        // hand-out, then the schedule.
        $exempt      = EnrollmentService::isDripExempt($userId, $courseId);
        $accessSince = $exempt ? null : EnrollmentService::dripAnchor($userId, $courseId);
        $handed = $exempt ? [] : GroupService::unlockedChaptersForUser($userId, $courseId);
        $held   = $exempt ? [] : GroupService::lockedChaptersForUser($userId, $courseId);

        $out = [];
        foreach (ChapterService::listByCourse($courseId) as $chapter) {
            $id     = (int) $chapter['id'];
            $at     = self::unlockAt($chapter, $accessSince);
            $isHeld = in_array($id, $held, true);
            $out[$id] = [
                'unlocked'  => !$isHeld
                    && (in_array($id, $handed, true) || $at === null || (Database::epoch($at) ?? 0) <= time()),
                'unlock_at' => $at,
                'held'      => $isHeld,
            ];
        }
        return $out;
    }

    /** Whether a lesson's chapter is open to this learner. Not called for managers. */
    public static function lessonUnlocked(int $userId, array $lesson): bool
    {
        $courseId = (int) $lesson['course_id'];
        if (EnrollmentService::isDripExempt($userId, $courseId)) {
            return true;
        }
        $chapter = ChapterService::getById((int) $lesson['chapter_id']);
        if ($chapter === null) {
            return true;
        }
        // A hold beats both the schedule and an early hand-out.
        if (in_array((int) $chapter['id'], GroupService::lockedChaptersForUser($userId, $courseId), true)) {
            return false;
        }
        if (in_array((int) $chapter['id'], GroupService::unlockedChaptersForUser($userId, $courseId), true)) {
            return true;
        }
        $accessSince = EnrollmentService::dripAnchor($userId, $courseId);
        return self::isUnlocked($chapter, $accessSince);
    }

    /** First incomplete lesson in an unlocked chapter (for Resume), or null. */
    public static function firstAvailableIncomplete(int $userId, int $courseId): ?int
    {
        $status   = self::chapterStatus($userId, $courseId);
        $progress = LessonService::progressForCourse($userId, $courseId);
        foreach (LessonService::orderedForCourse($courseId, true) as $lesson) {
            if (!($status[(int) $lesson['chapter_id']]['unlocked'] ?? true)) {
                continue;
            }
            if (($progress[(int) $lesson['id']] ?? '') !== 'completed') {
                return (int) $lesson['id'];
            }
        }
        return null;
    }

    /**
     * Where a schedule sits in a course: the last chapter opened, the next
     * one, and when it opens.
     *
     * @return array{position: int, total: int, current: ?array, next: ?array, next_at: ?string}
     */
    public static function schedulePosition(int $courseId, ?string $anchor): array
    {
        $chapters = ChapterService::listByCourse($courseId);
        $out = ['position' => 0, 'total' => count($chapters), 'current' => null, 'next' => null, 'next_at' => null];

        foreach ($chapters as $i => $chapter) {
            if (self::isUnlocked($chapter, $anchor)) {
                $out['position'] = $i + 1;
                $out['current']  = $chapter;
                continue;
            }
            $out['next']    = $chapter;
            $out['next_at'] = self::unlockAt($chapter, $anchor);
            break;
        }
        return $out;
    }

    /** The UTC class start that would open this chapter right now. */
    public static function startDateToOpen(array $chapter): string
    {
        $days = max(0, (int) ($chapter['drip_days'] ?? 0));
        return gmdate('Y-m-d H:i:s', time() - $days * 86400);
    }

    /** "Unlocks on <date>", or empty when already available. */
    public static function unlockLabel(?string $unlockAt): string
    {
        $at = Database::epoch($unlockAt);
        if ($at === null || $at <= time()) {
            return '';
        }
        // Shown in the display timezone.
        return 'Unlocks on ' . date('F j, Y', $at);
    }

    /**
     * Label for a locked chapter: its unlock date, or that it is held.
     *
     * @param array{unlocked: bool, unlock_at: ?string, held?: bool}|null $status
     */
    public static function lockedLabel(?array $status): string
    {
        if ($status === null || !empty($status['unlocked'])) {
            return '';
        }
        if (!empty($status['held'])) {
            return 'Held by your instructor';
        }
        return self::unlockLabel($status['unlock_at']);
    }
}
