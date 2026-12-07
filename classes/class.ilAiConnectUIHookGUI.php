<?php

declare(strict_types=1);

use AiConnect\Usage\ProfileUsagePage;
use ILIAS\User\Privacy\SettingsGUI as PrivacySettingsGUI;
use ILIAS\User\Profile\PersonalProfileGUI;

/**
 * Two things, both about one user seeing their own AI token consumption.
 *
 * `modifyGUI()` hangs an extra tab into the personal profile, and `executeCommand()` renders the
 * page behind it. They are in the same class because `ilUIPluginRouterGUI` instantiates a plugin
 * GUI by name and ILIAS only knows this one for this plugin; the page itself lives in
 * `AiConnect\Usage\ProfileUsagePage`, which is where anything worth reading is.
 *
 * ILIAS reads the ctrl structure from a build artifact, exactly as it does for `plugin.xml`, so a
 * new command here needs `composer dump-autoload` in the ILIAS root before it can be reached.
 *
 * @ilCtrl_isCalledBy ilAiConnectUIHookGUI: ilUIPluginRouterGUI
 */
class ilAiConnectUIHookGUI extends ilUIHookPluginGUI
{
    public const string SHOW_PROFILE_USAGE = 'showProfileUsage';

    /**
     * The id of the tab this plugin adds. Also the guard against adding it twice: this hook runs
     * on every tab rendering, including the one on this plugin's own page, which rebuilds the
     * profile tabs and would otherwise match its own work.
     */
    public const string PROFILE_USAGE_TAB = 'aiconnect_profile_usage';

    /**
     * The tabs `ILIAS\User\Profile\PersonalProfileGUI::setTabs()` puts up. All three have to be
     * present before the extra tab is added: a single id is a name another component could
     * plausibly use as well, three together are that one screen.
     */
    private const array PROFILE_TAB_IDS = ['personal_data', 'public_profile', 'visibility_settings'];

    /**
     * Adds the "AI usage" tab to the personal profile.
     *
     * Runs inside the rendering of every tab bar in ILIAS, so it does as little as possible and
     * never throws: a failure here would take down whatever page was being rendered, and none of
     * those pages is this plugin's.
     *
     * @param array<string, mixed> $a_par
     */
    public function modifyGUI(string $a_comp, string $a_part, array $a_par = []): void
    {
        if ($a_part !== 'tabs') {
            return;
        }

        try {
            $tabs = $a_par['tabs'] ?? null;

            if (!$tabs instanceof ilTabsGUI || !$this->isPersonalProfile($tabs)) {
                return;
            }

            global $DIC;

            if ($DIC->user()->isAnonymous()) {
                return;
            }

            $tabs->addTab(
                self::PROFILE_USAGE_TAB,
                $this->plugin()->txt('profile_usage_tab'),
                $DIC->ctrl()->getLinkTargetByClass(
                    [ilUIPluginRouterGUI::class, self::class],
                    self::SHOW_PROFILE_USAGE,
                ),
            );
        } catch (Throwable $e) {
            ilAiConnectPlugin::getLogger()->error(
                'AiConnect could not add the profile usage tab: ' . $e->getMessage(),
            );
        }
    }

    /**
     * @throws ilCtrlException
     */
    public function executeCommand(): void
    {
        global $DIC;

        if ($DIC->user()->isAnonymous()) {
            $DIC['ilErr']->raiseError($DIC->language()->txt('permission_denied'), $DIC['ilErr']->MESSAGE);
            return;
        }

        $cmd = $DIC->ctrl()->getCmd(self::SHOW_PROFILE_USAGE);

        if ($cmd !== self::SHOW_PROFILE_USAGE) {
            $DIC['ilErr']->raiseError($DIC->language()->txt('permission_denied'), $DIC['ilErr']->MESSAGE);
            return;
        }

        $this->showProfileUsage();
    }

    /**
     * @throws ilCtrlException
     */
    private function showProfileUsage(): void
    {
        global $DIC;

        $main_tpl = $DIC->ui()->mainTemplate();

        $this->rebuildProfileTabs();
        $DIC->tabs()->activateTab(self::PROFILE_USAGE_TAB);

        $main_tpl->setTitle($DIC->language()->txt('personal_profile'));
        $main_tpl->setContent((new ProfileUsagePage($DIC, $this->plugin()))->render());
        $main_tpl->printToStdout();
    }

    /**
     * The profile's own tabs, rebuilt on this plugin's page.
     *
     * This page is routed through `ilUIPluginRouterGUI`, so ILIAS puts no tabs up at all and the
     * user would land on a page with no way back. The links are built from `ilDashboardGUI`, which
     * is the base class that reaches the profile, and every one of them is guarded: a renamed core
     * class should cost the reader one link, not the whole page.
     *
     * @throws ilCtrlException
     */
    private function rebuildProfileTabs(): void
    {
        global $DIC;

        $tabs = $DIC->tabs();
        $lng = $DIC->language();

        // The profile's tab captions live in the `user` module, which ILIAS only loads for the
        // components that ask for it. This page is routed through ilUIPluginRouterGUI, which asks
        // for nothing, so without this the four rebuilt tabs render as -user_profile_data- and its
        // siblings. `export` and `import` are in `common` and are always there.
        $lng->loadLanguageModule('user');

        $this->addCoreTab(
            'personal_data',
            $lng->txt('user_profile_data'),
            [ilDashboardGUI::class, PersonalProfileGUI::class],
            'showPersonalData',
        );
        $this->addCoreTab(
            'public_profile',
            $lng->txt('user_publish_options'),
            [ilDashboardGUI::class, PersonalProfileGUI::class],
            'showPublicProfile',
        );
        $this->addCoreTab(
            'visibility_settings',
            $lng->txt('user_visibility_settings'),
            [ilDashboardGUI::class, PersonalProfileGUI::class, PrivacySettingsGUI::class],
            '',
        );
        $this->addCoreTab(
            'export',
            $lng->txt('export') . '/' . $lng->txt('import'),
            [ilDashboardGUI::class, PersonalProfileGUI::class],
            'showExportImport',
        );

        $tabs->addTab(
            self::PROFILE_USAGE_TAB,
            $this->plugin()->txt('profile_usage_tab'),
            $DIC->ctrl()->getLinkTargetByClass(
                [ilUIPluginRouterGUI::class, self::class],
                self::SHOW_PROFILE_USAGE,
            ),
        );
    }

    /**
     * @param list<class-string> $path
     */
    private function addCoreTab(string $id, string $title, array $path, string $cmd): void
    {
        global $DIC;

        try {
            $DIC->tabs()->addTab($id, $title, $DIC->ctrl()->getLinkTargetByClass($path, $cmd));
        } catch (Throwable $e) {
            ilAiConnectPlugin::getLogger()->warning(
                'AiConnect could not rebuild the profile tab "' . $id . '": ' . $e->getMessage(),
            );
        }
    }

    private function isPersonalProfile(ilTabsGUI $tabs): bool
    {
        $ids = array_column($tabs->target, 'id');

        if (in_array(self::PROFILE_USAGE_TAB, $ids, true)) {
            return false;
        }

        foreach (self::PROFILE_TAB_IDS as $required) {
            if (!in_array($required, $ids, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The plugin object. `getPluginObject()` is only filled in when ILIAS constructed this class as
     * a hook; `ilUIPluginRouterGUI` constructs it with `new`, so the page rendering has to look it
     * up itself.
     */
    private function plugin(): ilPlugin
    {
        $plugin = $this->getPluginObject();

        if ($plugin instanceof ilPlugin) {
            return $plugin;
        }

        global $DIC;

        return $DIC['component.factory']->getPlugin(ilAiConnectPlugin::PLUGIN_ID);
    }
}
