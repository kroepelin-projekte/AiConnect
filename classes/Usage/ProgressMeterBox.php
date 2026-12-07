<?php

declare(strict_types=1);

namespace AiConnect\Usage;

use ILIAS\DI\Container;
use ILIAS\UI\Component\Component;

/**
 * A Progress Meter kept to a readable width.
 *
 * The Kitchen Sink meter is fluid: `.il-chart-progressmeter-box` has no width of its own, so it
 * takes whatever its container offers and draws a gauge the width of the page. Half a screen of
 * dial for two numbers reads like a decoration rather than a figure, and at that size the score
 * text - which is SVG text scaled with the viewBox - grows with it.
 *
 * `fixedSize()` is the core answer to this and would need no CSS, but it is a hard `width: 350px`
 * inside a box with `overflow: hidden`, so on a narrow screen the gauge is cut off rather than
 * scaled. A `max-width` keeps the meter small where there is room and lets it shrink where there
 * is not.
 *
 * The rule is scoped to a wrapper of this plugin's own rather than written against
 * `.il-chart-progressmeter-box` globally: the same page may carry core meters - the profile's
 * learning progress does - and those are not ours to resize.
 */
final class ProgressMeterBox
{
    /** Mirrored in the CSS below; kept as a constant so the two cannot drift apart. */
    private const int MAX_WIDTH_PX = 300;

    private const string CSS_CLASS = 'aiconnect-progressmeter';

    /**
     * Wraps a meter in that container, and puts the rule on the page the first time it is asked.
     *
     * `addInlineCss()` writes into the main template's head, so it has to happen while the page is
     * still being assembled - which is where every caller is - and a second call would only repeat
     * the same block, hence the flag.
     */
    public static function constrain(Container $dic, Component $meter): Component
    {
        self::addCss($dic);

        return $dic->ui()->factory()->legacy()->content(
            '<div class="' . self::CSS_CLASS . '">'
            . $dic->ui()->renderer()->render($meter)
            . '</div>',
        );
    }

    private static function addCss(Container $dic): void
    {
        static $added = false;

        if ($added) {
            return;
        }

        $added = true;

        $dic->ui()->mainTemplate()->addInlineCss(
            '.' . self::CSS_CLASS . ' .il-chart-progressmeter-box { max-width: ' . self::MAX_WIDTH_PX . 'px; margin-bottom: 20px; }',
        );
    }
}
