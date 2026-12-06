<?php
/**
 * What the sidebar's unread bubbles show for one person: chat, Teams
 * discussions, and email. Shared by layout/sidebar-nav.php and nav-unread.php.
 *
 * Reads stored counts only; never calls chat, mail or Graph during a request.
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

namespace Lms;

final class NavUnreadService
{
    /**
     * The links and counts behind this person's bubbles.
     *
     * @param array<string, mixed> $user the signed-in user (Auth::currentUser)
     * @return array{
     *   msLinksOk: bool,
     *   passwordOnly: bool,
     *   schoolMailbox: ?array,
     *   schoolWebmail: string,
     *   msUnread: array{mail:int, teams:array<int,int>},
     *   discChannels: list<array{title:string, token:string, unread:int}>,
     *   chatChannels: list<array{id:int, name:string, link:string, unread:int}>
     * }
     */
    public static function state(array $user): array
    {
        $uid = (int) $user['id'];

        // Microsoft 365 links only when the user's email domain matches the site's.
        $msLinksOk = OidcService::siteDomainMatches((string) ($user['email'] ?? ''));

        // A password-only account has no Microsoft sign-in, so its Email link
        // opens the school webmail.
        $passwordOnly  = ($user['auth_source'] ?? 'local') === 'local' && (string) ($user['sso_link'] ?? '') === '';
        $schoolMailbox = $passwordOnly ? MailboxService::activeForUser($uid) : null;
        $schoolWebmail = $schoolMailbox !== null ? MailboxService::webmailLink($schoolMailbox) : '';

        // Office 365 unread counts, read from the ms-unread cache.
        $msUnread = $msLinksOk ? MsUnreadService::forUser($uid) : ['mail' => 0, 'teams' => []];

        // Courses with a Teams channel this user may view. Mirrors courses/discussions.php.
        $discChannels = [];
        if ($msLinksOk && TeamsService::isEnabled()) {
            $rows = Database::run(
                'SELECT c.* FROM courses c JOIN course_teams ct ON ct.course_id = c.id ORDER BY c.title'
            )->fetchAll();
            foreach ($rows as $dc) {
                if (CourseService::canViewContent($uid, $dc)) {
                    $discChannels[] = [
                        'title'  => (string) $dc['title'],
                        'token'  => TeamsService::tokenFor((int) $dc['id']),
                        'unread' => $msUnread['teams'][(int) $dc['id']] ?? 0,
                    ];
                }
            }
        }

        // This user's channels on the school chat server, direct messages first.
        $chatChannels = ChatService::channelsForUser($uid);
        $chatDm = ChatService::directMessagesForUser($uid);
        if ($chatDm !== null) {
            array_unshift($chatChannels, $chatDm);
        }

        return [
            'msLinksOk'     => $msLinksOk,
            'passwordOnly'  => $passwordOnly,
            'schoolMailbox' => $schoolMailbox,
            'schoolWebmail' => $schoolWebmail,
            'msUnread'      => $msUnread,
            'discChannels'  => $discChannels,
            'chatChannels'  => $chatChannels,
        ];
    }

    /**
     * The count for the Email link, from whichever mailbox that link opens.
     *
     * @param array<string, mixed> $state from state()
     */
    public static function mailCount(array $state): int
    {
        if ($state['schoolWebmail'] !== '') {
            return (int) ($state['schoolMailbox']['unread'] ?? 0);
        }
        if ($state['passwordOnly'] && $state['schoolMailbox'] !== null) {
            return 0;
        }
        if ($state['msLinksOk'] && OidcService::mailEnabled()) {
            return (int) $state['msUnread']['mail'];
        }
        return 0;
    }

    /**
     * Every bubble's count, keyed the way the sidebar marks them with
     * data-unread: "chat", "chat:<id>", "disc", "disc:<token>", "mail".
     *
     * @param array<string, mixed> $state from state()
     * @return array<string, int>
     */
    public static function counts(array $state): array
    {
        $out = [];
        if ($state['chatChannels'] !== []) {
            $out['chat'] = array_sum(array_column($state['chatChannels'], 'unread'));
            foreach ($state['chatChannels'] as $ch) {
                $out['chat:' . (int) $ch['id']] = (int) $ch['unread'];
            }
        }
        if ($state['discChannels'] !== []) {
            $out['disc'] = array_sum(array_column($state['discChannels'], 'unread'));
            foreach ($state['discChannels'] as $dc) {
                $out['disc:' . $dc['token']] = (int) $dc['unread'];
            }
        }
        $out['mail'] = self::mailCount($state);
        return $out;
    }

    /** The bubble markup. */
    public static function bubble(int $count): string
    {
        if ($count <= 0) {
            return '';
        }
        $label = $count > 99 ? '99+' : (string) $count;
        return '<span class="nav-unread" title="' . htmlspecialchars($count . ' unread', ENT_QUOTES, 'UTF-8') . '">'
             . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>';
    }
}
