<?php

/**
 * The CSS classes an admin-uploaded template may use.
 *
 * An allow-list, not a list of forbidden classes: only Bootstrap 4 layout,
 * text, color and component classes that stay inside the card are allowed.
 * Anything else (fixed or absolute positioning, modals, stretched-link,
 * classes core scripts look for) is removed from the output, and the
 * manager's check reports it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher
 * @copyright Copyright (c) 2026 David Eschelbacher
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\UserTemplates;

final class AllowedClasses
{
    private const BREAKPOINTS = ['sm', 'md', 'lg', 'xl'];

    private const COLORS = ['primary', 'secondary', 'success', 'danger', 'warning', 'info', 'light', 'dark'];

    private const PLAIN = [
        // Layout
        'container', 'container-fluid', 'row', 'no-gutters', 'clearfix', 'float-left', 'float-right', 'float-none',
        // Text
        'small', 'lead', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'initialism', 'mark',
        'text-left', 'text-center', 'text-right', 'text-nowrap', 'text-truncate', 'text-break', 'text-wrap',
        'text-uppercase', 'text-lowercase', 'text-capitalize', 'text-monospace',
        'text-muted', 'text-body', 'text-white', 'text-black-50', 'text-white-50',
        'font-weight-bold', 'font-weight-bolder', 'font-weight-normal', 'font-weight-light',
        'font-weight-lighter', 'font-italic',
        // Backgrounds and borders
        'bg-white', 'bg-transparent', 'border', 'border-0', 'border-top', 'border-bottom', 'border-left',
        'border-right', 'border-white', 'rounded', 'rounded-0', 'rounded-top', 'rounded-bottom', 'rounded-left',
        'rounded-right', 'rounded-circle', 'rounded-pill', 'shadow-none', 'shadow-sm',
        // Components that stay inside the card
        'badge', 'badge-pill', 'alert', 'card', 'card-body', 'card-title', 'card-subtitle', 'card-text',
        'btn', 'btn-sm', 'btn-link',
        'table', 'table-sm', 'table-striped', 'table-bordered', 'table-borderless', 'table-hover',
        'table-responsive', 'list-unstyled', 'list-inline', 'list-inline-item',
        // Flex
        'flex-row', 'flex-column', 'flex-wrap', 'flex-nowrap', 'flex-fill', 'flex-grow-0', 'flex-grow-1',
        'flex-shrink-0', 'flex-shrink-1',
        // Sizing
        'w-25', 'w-50', 'w-75', 'w-100', 'w-auto', 'mw-100',
    ];

    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $classes = self::PLAIN;

        foreach (self::COLORS as $color) {
            array_push(
                $classes,
                "text-$color",
                "bg-$color",
                "border-$color",
                "badge-$color",
                "alert-$color",
                "btn-$color",
                "btn-outline-$color",
                "table-$color",
            );
        }

        $columns = ['col', 'col-auto'];
        for ($i = 1; $i <= 12; $i++) {
            $columns[] = "col-$i";
            $columns[] = "offset-$i";
        }
        $display = ['none', 'inline', 'inline-block', 'block', 'flex', 'inline-flex'];
        foreach ($display as $value) {
            $classes[] = "d-$value";
        }
        foreach (self::BREAKPOINTS as $bp) {
            $columns[] = "col-$bp";
            $columns[] = "col-$bp-auto";
            for ($i = 1; $i <= 12; $i++) {
                $columns[] = "col-$bp-$i";
                $columns[] = "offset-$bp-$i";
            }
            foreach ($display as $value) {
                $classes[] = "d-$bp-$value";
            }
        }
        array_push($classes, ...$columns);

        foreach (['start', 'end', 'center', 'between', 'around'] as $value) {
            $classes[] = "justify-content-$value";
        }
        foreach (['start', 'end', 'center', 'baseline', 'stretch'] as $value) {
            $classes[] = "align-items-$value";
            $classes[] = "align-self-$value";
        }

        foreach (['m', 'p'] as $property) {
            foreach (['', 't', 'b', 'l', 'r', 'x', 'y'] as $side) {
                for ($size = 0; $size <= 5; $size++) {
                    $classes[] = "$property$side-$size";
                }
                if ($property === 'm') {
                    $classes[] = "m$side-auto";
                }
            }
        }

        return array_values(array_unique($classes));
    }
}
