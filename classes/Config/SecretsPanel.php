<?php

declare(strict_types=1);

namespace AiConnect\Config;

use AiConnect\Platform\ApiStandard;
use AiConnect\Platform\PlatformConfig;
use ilAiConnectConfigGUI;
use ILIAS\DI\Container;
use ILIAS\UI\Component\Component;
use ILIAS\UI\Component\Modal\Interruptive;
use ilPlugin;
use ilSetting;

/**
 * What the *Einstellungen* tab says about the credentials it no longer holds, and about the
 * platform they belong to.
 *
 * The platform's URL and API standard are read from the same file (see Secrets for why). Unlike
 * the keys they are not secret, so this panel prints them - an administrator who cannot change
 * them should at least be able to see where the requests go.
 *
 * The two API keys moved out of `ilSetting` and into `<client data dir>/AiConnect/.env` (see
 * AiConnect\Config\Secrets). That leaves the configuration GUI with a job it did not have before:
 * the keys are set somewhere it cannot write, so it has to make the state of that file legible -
 * where it is, whether it could be read, and which of the two variables arrived - and it has to
 * say what to put in it when it is not there.
 *
 * What it must never do is print a key, and there is no exception to that - not even for the
 * leftovers of an installation upgraded from the version that kept them in `ilSetting`. Those are
 * announced as a message and removed with a button, and the message says which two rows of the
 * settings table hold them. A rendered page is seen by whoever is standing behind the
 * administrator and lives on in a browser cache and a screenshot; a `SELECT` is not.
 */
final class SecretsPanel
{
    /**
     * The settings keywords the two keys used to live under.
     *
     * Read only to notice that they are still there and to offer their removal. Nothing in the
     * plugin reads them for a value any more.
     *
     * @var array<string, string>
     */
    public const array LEGACY_SETTINGS = [
        'platform_api_key' => Secrets::PLATFORM_API_KEY,
        'store_api_key' => Secrets::STORE_API_KEY,
    ];

    private ?Interruptive $legacy_modal = null;

    public function __construct(
        private readonly Container $dic,
        private readonly ilPlugin $plugin,
        private readonly ilSetting $settings,
    ) {}

    /**
     * The panel, the verdict above it and the buttons below it.
     *
     * @return list<Component>
     */
    public function components(): array
    {
        $f = $this->dic->ui()->factory();
        $secrets = Secrets::instance();
        $components = [];

        $platform_problem = PlatformConfig::forChat($secrets)->problem();

        // The platform decides whether the plugin runs at all, so anything missing there is a
        // failure and not a hint. A missing store key only switches the similarity search off,
        // which an installation may well want - hence the middle state.
        if ($platform_problem !== null) {
            $components[] = $f->messageBox()->failure($this->platformProblemMessage($platform_problem, $secrets));
        } elseif (!$secrets->has(Secrets::STORE_API_KEY)) {
            $components[] = $f->messageBox()->info($this->plugin->txt('secrets_store_missing'));
        }

        if ($secrets->isWorldReadable()) {
            $components[] = $f->messageBox()->failure(
                sprintf($this->plugin->txt('secrets_world_readable'), $secrets->permissions()),
            );
        }

        $components[] = $f->panel()->standard(
            $this->plugin->txt('secrets_section_label'),
            $f->legacy()->content($this->html($secrets)),
        );

        // A plain link back to this tab. There is nothing to invalidate: Secrets reads the file
        // once per request, so the next request is the fresh look - and a command that existed
        // only to say so would be one more entry in COMMAND_TABS to keep correct.
        $components[] = $f->button()->standard(
            $this->plugin->txt('secrets_recheck'),
            $this->dic->ctrl()->getLinkTargetByClass(
                ilAiConnectConfigGUI::class,
                ilAiConnectConfigGUI::SHOW_CONFIG,
            ),
        );

        // The modal belongs to the toolbar button addToolbar() puts up, and has to be rendered
        // somewhere for its signal to have anything to open.
        if ($this->hasLegacyValues()) {
            $components[] = $this->legacyModal();
        }

        return $components;
    }

    /**
     * Whether either key is still sitting in the settings table.
     */
    public function hasLegacyValues(): bool
    {
        foreach (array_keys(self::LEGACY_SETTINGS) as $keyword) {
            if ((string) $this->settings->get($keyword, '') !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Take the leftover keys out of the settings table.
     */
    public function deleteLegacyValues(): void
    {
        foreach (array_keys(self::LEGACY_SETTINGS) as $keyword) {
            $this->settings->delete($keyword);
        }
    }

    /**
     * The button that removes the keys an installation stored before they moved into the file.
     *
     * In the toolbar rather than in the panel, next to the other actions of this administration -
     * and only while there is something to remove.
     */
    public function addToolbar(): void
    {
        if (!$this->hasLegacyValues()) {
            return;
        }

        $this->dic->toolbar()->addComponent(
            $this->dic->ui()->factory()->button()->standard(
                $this->plugin->txt('secrets_legacy_delete'),
                '#',
            )->withOnClick($this->legacyModal()->getShowSignal()),
        );
    }

    /**
     * Say that the database still holds keys - without saying what they are.
     *
     * A message rather than a block on the page, because the only thing to convey is that an
     * action is outstanding. The values themselves are not shown and are not meant to be; the
     * message names the two settings rows instead, which is enough for somebody with database
     * access and nothing at all for anybody else.
     */
    public function announceLegacyValues(): void
    {
        if (!$this->hasLegacyValues()) {
            return;
        }

        $this->dic->ui()->mainTemplate()->setOnScreenMessage(
            'info',
            $this->plugin->txt('secrets_legacy_info'),
        );
    }

    private function legacyModal(): Interruptive
    {
        return $this->legacy_modal ??= $this->dic->ui()->factory()->modal()->interruptive(
            $this->plugin->txt('secrets_legacy_delete'),
            $this->plugin->txt('secrets_legacy_delete_confirm'),
            $this->dic->ctrl()->getLinkTargetByClass(
                ilAiConnectConfigGUI::class,
                ilAiConnectConfigGUI::DELETE_LEGACY_KEYS,
            ),
        );
    }

    private function html(Secrets $secrets): string
    {
        $rows = [
            $this->plugin->txt('secrets_file_label') => $secrets->path() === ''
                ? $this->plugin->txt('secrets_status_no_data_dir')
                : '<code>' . $this->escape($secrets->path()) . '</code>',
            $this->plugin->txt('secrets_status_label') => $this->escape($this->status($secrets)),
        ];

        foreach (Secrets::NAMES as $name) {
            $rows['<code>' . $this->escape($name) . '</code>'] = $this->valueCell($name, $secrets);
        }

        $html = '<dl>';
        foreach ($rows as $label => $value) {
            $html .= '<dt>' . $label . '</dt><dd style="margin-bottom: .5em;">' . $value . '</dd>';
        }
        $html .= '</dl>';

        $html .= '<p>' . nl2br(stripcslashes($this->escape($this->plugin->txt('secrets_byline')))) . '</p>';

        // The template is shown whenever anything is missing, not only when the file is: a file
        // holding one of the two variables needs the other line added, and having the line to hand
        // is the whole service this panel performs.
        if (PlatformConfig::forChat($secrets)->problem() !== null || !$secrets->has(Secrets::STORE_API_KEY)) {
            $template = '';
            foreach (Secrets::NAMES as $name) {
                $template .= $name . '="' . $this->placeholder($name) . '"' . "\n";
            }

            $html .= '<p>' . $this->escape($this->plugin->txt('secrets_template_label')) . '</p>'
                . $this->preformatted($this->escape($template))
                . '<p>' . nl2br($this->escape($this->plugin->txt('secrets_template_hint'))) . '</p>'
                . '<p>' . $this->escape($this->plugin->txt('secrets_template_reference')) . '</p>';
        }

        return $html;
    }

    /**
     * The failure message for the first thing that keeps the platform from working.
     *
     * An unknown API standard names the values that would be accepted, taken from ApiStandard
     * itself - so the list is right the moment a standard is added, without a language file to
     * keep in step.
     */
    private function platformProblemMessage(string $problem, Secrets $secrets): string
    {
        return match ($problem) {
            PlatformConfig::PROBLEM_NO_URL => sprintf(
                $this->plugin->txt('secrets_platform_url_missing'),
                Secrets::PLATFORM_BASE_URL,
            ),
            PlatformConfig::PROBLEM_INVALID_URL => sprintf(
                $this->plugin->txt('secrets_platform_url_invalid'),
                Secrets::PLATFORM_BASE_URL,
            ),
            PlatformConfig::PROBLEM_UNKNOWN_API => sprintf(
                $this->plugin->txt('secrets_platform_api_unknown'),
                Secrets::PLATFORM_API,
                $secrets->get(Secrets::PLATFORM_API),
                implode(', ', ApiStandard::allowedValues()),
            ),
            default => $this->plugin->txt('secrets_platform_missing'),
        };
    }

    /**
     * A key is set or missing and nothing more; the URL and the standard are shown as they are.
     */
    private function valueCell(string $name, Secrets $secrets): string
    {
        if (!in_array($name, Secrets::DISPLAYABLE, true)) {
            return $this->escape(
                $this->plugin->txt($secrets->has($name) ? 'secrets_value_set' : 'secrets_value_missing'),
            );
        }

        if ($secrets->has($name)) {
            return '<code>' . $this->escape($secrets->get($name)) . '</code>';
        }

        // An absent standard is not a gap: it means the default, and the panel says which.
        if ($name === Secrets::PLATFORM_API) {
            return $this->escape(sprintf(
                $this->plugin->txt('secrets_value_default'),
                ApiStandard::DEFAULT->value,
            ));
        }

        return $this->escape($this->plugin->txt('secrets_value_missing'));
    }

    /**
     * What the template line suggests for a variable - a real value where there is a sensible one,
     * an ellipsis where the administrator has to fill something in.
     */
    private function placeholder(string $name): string
    {
        return match ($name) {
            Secrets::PLATFORM_API => ApiStandard::DEFAULT->value,
            Secrets::PLATFORM_BASE_URL => 'https://…',
            default => '…',
        };
    }

    private function status(Secrets $secrets): string
    {
        return match ($secrets->error()) {
            Secrets::ERROR_NO_DATA_DIR => $this->plugin->txt('secrets_status_no_data_dir'),
            Secrets::ERROR_UNREADABLE => $this->plugin->txt('secrets_status_unreadable'),
            Secrets::ERROR_UNPARSABLE => $this->plugin->txt('secrets_status_unparsable'),
            default => $secrets->fileExists()
                ? sprintf($this->plugin->txt('secrets_status_read'), $secrets->permissions())
                : $this->plugin->txt('secrets_status_absent'),
        };
    }

    private function preformatted(string $content): string
    {
        return '<pre style="white-space: pre-wrap; margin: .25em 0; padding: .75em;'
            . ' max-height: 20em; overflow: auto;">' . $content . '</pre>';
    }

    private function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
