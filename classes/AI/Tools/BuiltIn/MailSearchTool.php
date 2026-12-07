<?php

declare(strict_types=1);

namespace AiConnect\Tools\BuiltIn;

use ILIAS\Data\Order;
use ILIAS\DI\Container;
use ILIAS\Mail\Folder\MailFolderData;
use ILIAS\Mail\Message\MailBoxOrderColumn;
use ILIAS\Mail\Message\MailBoxQuery;
use ILIAS\Mail\Message\MailRecordData;
use ilAiConnectPlugin;
use ilMail;
use ilMailbox;
use ilMailGlobalServices;
use ilMailUserCache;
use Throwable;

/**
 * Search in the asking user's own ILIAS mailbox.
 *
 * "What did my tutor write about the deadline?" is a question the similarity search cannot answer -
 * internal mail is not in the vector index and must not be, because a mailbox is one person's and
 * the index is shared. This tool reads that one person's mailbox, in their own request.
 *
 * The isolation is structural rather than a check that could be forgotten. `MailBoxQuery` is built
 * with a user id and puts `m.user_id = ?` into every statement it produces; ILIAS stores one row per
 * mailbox, so the sender's copy and the recipient's copy are different rows. There is no argument
 * here that could name another mailbox, and no code path that reads one.
 *
 * Two smaller decisions that are easy to undo by accident:
 *
 * - **Subject and body are matched with OR.** `MailBoxQuery` ANDs its conditions, so asking it for
 *   both at once finds only mails with the word in the subject *and* in the text - which is nearly
 *   nothing. Two queries, merged here, are what "search my mail for X" means.
 * - **The message text is included, shortened.** Returning subjects alone would send the model back
 *   for a second round on almost every question, and it has no tool to fetch one mail with.
 */
final class MailSearchTool
{
    private const int DEFAULT_LIMIT = 10;
    private const int MAX_LIMIT = 25;
    private const int MAX_BODY_CHARS = 600;

    private Container $dic;

    public function __construct()
    {
        global $DIC;

        $this->dic = $DIC;
    }

    /**
     * Search the asking user's own ILIAS mailbox.
     *
     * @param string $query Text to look for in the subject or the message. Leave empty to get the newest mails of the folder.
     * @param string $folder Which folder to search: "inbox", "sent", "drafts", "trash" or "all". Defaults to "inbox".
     * @param int $limit How many mails to return at most, between 1 and 25. Defaults to 10.
     */
    public function __invoke(string $query = '', string $folder = 'inbox', int $limit = self::DEFAULT_LIMIT): string
    {
        try {
            return $this->search(
                trim($query),
                strtolower(trim($folder)) ?: 'inbox',
                max(1, min(self::MAX_LIMIT, $limit)),
            );
        } catch (Throwable $e) {
            ilAiConnectPlugin::getLogger()->warning('AiConnect mail search tool failed: ' . $e->getMessage());

            return 'The mailbox could not be read.';
        }
    }

    private function search(string $query, string $folder, int $limit): string
    {
        $user_id = $this->dic->user()->getId();

        if (!$this->dic->rbac()->system()->checkAccess('internal_mail', ilMailGlobalServices::getMailObjectRefId())) {
            return 'The asking user is not allowed to use the internal mail system.';
        }

        $mailbox = new ilMailbox($user_id);
        $folders = $this->folders($mailbox);
        $folder_id = $this->folderId($folder, $folders);

        // The folders a user could sensibly ask for, for the error message below. The root of the
        // user's own folders ("Eigene Ordner") is left out: it is a container in the folder tree,
        // it never holds a mail, and offering it as a search target only invites an empty answer.
        $named = [];
        foreach ($folders as $data) {
            if (!$data->isUserLocalFolder()) {
                $named[] = '"' . $data->getTitle() . '"';
            }
        }

        if ($folder !== 'all' && $folder_id === null) {
            return 'Unknown folder "' . $folder . '". Use "inbox", "sent", "drafts", "trash", "all"'
                . ($named === [] ? '' : ' or one of: ' . implode(', ', $named))
                . '.';
        }

        $records = $this->records($user_id, $query, $folder_id, $limit);

        if ($records === []) {
            return $query === ''
                ? 'There are no mails in that folder.'
                : 'No mail of the asking user contains "' . $query . '".';
        }

        // One lookup for every sender at once: a mailbox page full of mails from the same course
        // would otherwise be one user record read per row.
        ilMailUserCache::preloadUserObjects(array_values(array_filter(array_map(
            static fn(MailRecordData $record): ?int => $record->hasPersonalSender() ? $record->getSenderId() : null,
            $records,
        ))));

        $readable = ReadableDate::forCurrentUser();
        $titles = [];
        foreach ($folders as $data) {
            $titles[$data->getFolderId()] = $data->getTitle();
        }

        $lines = [];
        foreach ($records as $record) {
            $lines[] = $this->line($record, $readable, $titles);
        }

        return count($lines) . (count($lines) === 1 ? ' mail' : ' mails')
            . " of the asking user:\n" . implode("\n", $lines);
    }

    /**
     * The matching mails, newest first.
     *
     * With a search term this runs twice - once against the subject, once against the text - and
     * merges by mail id, because the query object ANDs whatever it is given. Both runs ask for the
     * full limit, so a term that appears only in subjects still fills the answer.
     *
     * @return list<MailRecordData>
     */
    private function records(int $user_id, string $query, ?int $folder_id, int $limit): array
    {
        $base = (new MailBoxQuery($user_id))
            ->withOrderColumn(MailBoxOrderColumn::SEND_TIME)
            ->withOrderDirection(Order::DESC)
            ->withLimit($limit);

        if ($folder_id !== null) {
            $base = $base->withFolderId($folder_id);
        }

        if ($query === '') {
            return $base->query(false);
        }

        $found = [];
        foreach ([$base->withSubject($query), $base->withBody($query)] as $variant) {
            foreach ($variant->query(false) as $record) {
                $found[$record->getMailId()] = $record;
            }
        }

        usort(
            $found,
            static fn(MailRecordData $a, MailRecordData $b): int
                => ($b->getSendTime()?->getTimestamp() ?? 0) <=> ($a->getSendTime()?->getTimestamp() ?? 0),
        );

        return array_slice($found, 0, $limit);
    }

    /**
     * @param array<int, string> $folder_titles
     */
    private function line(MailRecordData $record, ReadableDate $readable, array $folder_titles): string
    {
        $parts = [];

        $sent = $record->getSendTime();
        $parts[] = '- ' . ($sent === null ? 'no date' : $readable->shortDateTime($sent));
        $parts[] = 'from: ' . $this->sender($record);

        $subject = trim((string) $record->getSubject());
        $parts[] = 'subject: "' . ($subject === '' ? '(no subject)' : $subject) . '"';

        $folder = $folder_titles[$record->getFolderId()] ?? '';
        if ($folder !== '') {
            $parts[] = 'folder: ' . $folder;
        }

        if (!$record->isRead()) {
            $parts[] = 'unread';
        }

        if ($record->hasAttachments()) {
            $parts[] = 'has attachments';
        }

        $body = $this->plainText((string) $record->getMessage());
        if ($body !== '') {
            $parts[] = 'text: ' . $body;
        }

        return implode(', ', $parts);
    }

    /**
     * Who sent it, under the same rules the mailbox itself applies.
     *
     * A system mail comes from the installation's mailer name, not from a person. For a real
     * sender `getPublicName()` is what decides how much of a name may be shown - the sender's own
     * profile setting - and a deleted account falls back to the name stored with the mail.
     */
    private function sender(MailRecordData $record): string
    {
        if (!$record->hasPersonalSender()) {
            $import = trim((string) $record->getImportName());

            return $import !== '' ? $import : ilMail::_getIliasMailerName();
        }

        $user = ilMailUserCache::getUserObjectById((int) $record->getSenderId());

        if ($user !== null) {
            return $user->getPublicName();
        }

        $import = trim((string) $record->getImportName());

        return $import !== '' ? $import . ' (deleted account)' : 'unknown sender';
    }

    /**
     * @return list<MailFolderData>
     */
    private function folders(ilMailbox $mailbox): array
    {
        try {
            return array_values($mailbox->getSubFolders());
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * The folder the model meant, or null for "every folder".
     *
     * The four well-known folders are matched by their type rather than by their title, because a
     * title is translated and a user can rename their own folders; a folder the user created is
     * matched by name, case-insensitively, so "search my folder Seminar" works.
     *
     * @param list<MailFolderData> $folders
     */
    private function folderId(string $folder, array $folders): ?int
    {
        if ($folder === 'all') {
            return null;
        }

        foreach ($folders as $data) {
            if ($data->isUserLocalFolder()) {
                continue;
            }

            $matches = match ($folder) {
                'inbox', 'posteingang' => $data->isInbox(),
                'sent', 'gesendet' => $data->isSent(),
                'drafts', 'entwuerfe', 'entwürfe' => $data->isDrafts(),
                'trash', 'papierkorb' => $data->isTrash(),
                'outbox', 'postausgang' => $data->isOutbox(),
                default => mb_strtolower($data->getTitle()) === $folder,
            };

            if ($matches) {
                return $data->getFolderId();
            }
        }

        return null;
    }

    /**
     * The message as running text: no markup, no runs of whitespace, and short enough that ten of
     * them do not fill the model's context on their own.
     */
    private function plainText(string $message): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags($message)));

        if ($text === '') {
            return '';
        }

        if (mb_strlen($text) <= self::MAX_BODY_CHARS) {
            return $text;
        }

        return mb_substr($text, 0, self::MAX_BODY_CHARS) . '...';
    }
}
