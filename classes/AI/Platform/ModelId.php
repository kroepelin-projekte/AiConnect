<?php

declare(strict_types=1);

namespace AiConnect\Platform;

/**
 * A model as the platform names it - `mistralai/Mistral-Nemo-Instruct-2407`, nothing in front.
 *
 * Until the platform became configurable the settings stored `"<Platform>: <model id>"`, with the
 * name of the one provider the plugin knew as the prefix. Those values are still in databases that
 * have not run the update step yet, and in any copy restored from before it, so every place that
 * reads a configured model goes through normalize(). It never fails: a value without a prefix comes
 * back as it went in.
 *
 * The prefix is recognised by its shape - a word, a colon and a **space** - not by its name, which
 * is why no provider has to be named here. A model id does not contain `": "`; the colon some do
 * contain (`llama3:8b`) is never followed by a space and is left alone.
 */
final class ModelId
{
    private const string LEGACY_PREFIX = '/^[A-Za-z][A-Za-z0-9_-]*: /';

    public static function normalize(?string $configured): string
    {
        $configured = trim((string) $configured);

        return trim((string) preg_replace(self::LEGACY_PREFIX, '', $configured, 1));
    }
}
