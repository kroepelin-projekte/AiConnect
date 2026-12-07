<?php

declare(strict_types=1);

namespace AiConnect\Tests\Support;

use ilCtrl;

/**
 * An `ilCtrl` that answers every link with `#`, for the manual tests of the configuration forms.
 *
 * ilCtrl cannot build a link outside a real request: the path to a plugin configuration GUI comes
 * from the call history (`ilAdministrationGUI` → `ilObjComponentSettingsGUI` → the GUI), not from
 * the static structure, so every `getLinkTarget*` throws "cannot find a path". Answering them all
 * with `#` takes the routing out of the picture and leaves what a command line can check: that
 * every Kitchen Sink input can be built, rendered and read back.
 *
 * ## Why this is a file of its own
 *
 * It used to be declared at the top of `tests/Manual/mcp.php`, and that broke the **ILIAS setup
 * build for the whole installation**. ILIAS autoloads plugin classes through a classmap built from
 * the plugin directory, `tests/` included, so the class name was mapped to a *script* - one that
 * bootstraps ILIAS as root at top level. Anything that then autoloaded the name executed the whole
 * script, which required `artifacts/bootstrap_default.php` on top of the setup's own
 * `bootstrap_setup.php` and died with "Cannot redeclare function entry_point()". Nothing in the
 * plugin referenced the name; the artifact builder found it because it extends `ilCtrl`.
 *
 * So: a class that a `tests/Manual` script needs goes in a file that declares **only** that class.
 * Loading it has to be harmless, because something will load it.
 */
final class StubCtrl extends ilCtrl
{
    /**
     * Built with `ReflectionClass::newInstanceWithoutConstructor()`, because `ilCtrl` takes twelve
     * constructor arguments and none of them matters to the six methods overridden here.
     */
    public static function create(): self
    {
        /** @var self $stub */
        $stub = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();

        return $stub;
    }

    public function getFormAction(object $a_gui_obj, ?string $a_fallback_cmd = null, ?string $a_anchor = null, bool $is_async = false, bool $has_xml_style = false): string
    {
        return '#';
    }

    public function getFormActionByClass($a_class, ?string $a_fallback_cmd = null, ?string $a_anchor = null, bool $is_async = false, bool $has_xml_style = false): string
    {
        return '#';
    }

    public function getLinkTarget(object $a_gui_obj, ?string $a_cmd = null, ?string $a_anchor = null, bool $is_async = false, bool $has_xml_style = false): string
    {
        return '#';
    }

    public function getLinkTargetByClass($a_class, ?string $a_cmd = null, ?string $a_anchor = null, bool $is_async = false, bool $has_xml_style = false): string
    {
        return '#';
    }

    public function setParameterByClass(string $a_class, string $a_parameter, $a_value): void {}

    public function clearParameterByClass(string $a_class, string $a_parameter): void {}
}
