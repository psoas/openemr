<?php

/**
 * Cleans the HTML an admin-uploaded template produces.
 *
 * Autoescaping protects patient data, but not HTML typed into the template
 * itself. This removes anything outside a short allow-list of layout tags
 * and attributes (including <details>/<summary>, so a card can show and
 * hide sections without any script): scripts, event handlers, iframes, forms, images, inline
 * styles, javascript: and external links, and the Bootstrap classes that
 * would let a card cover the rest of the page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher
 * @copyright Copyright (c) 2026 David Eschelbacher
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\UserTemplates;

use HTMLPurifier;
use HTMLPurifier_Config;
use HTMLPurifier_Context;
use HTMLPurifier_ErrorCollector;
use HTMLPurifier_HTMLDefinition;

final readonly class TemplateHtmlCleaner
{
    /** Tags a template may produce. */
    public const ALLOWED_ELEMENTS = [
        'div', 'span', 'p', 'br', 'hr', 'strong', 'b', 'em', 'i', 'u', 'small',
        'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'dl', 'dt', 'dd',
        'table', 'thead', 'tbody', 'tr', 'th', 'td', 'a', 'abbr',
        // Show/hide sections; the browser handles the click, no script.
        'details', 'summary',
    ];

    /** Attributes a template may produce: bare names on any allowed tag, `tag.name` on that tag only. */
    public const ALLOWED_ATTRIBUTES = [
        'class', 'title', 'a.href', 'th.colspan', 'th.rowspan', 'th.scope', 'td.colspan', 'td.rowspan',
        'details.open',
    ];

    public function clean(string $html): string
    {
        return $this->purifier(false)->purify($html);
    }

    /**
     * Describe what clean() would remove, for the upload check.
     *
     * Only removals are reported. Harmless rewrites (closing an open tag,
     * turning an entity into its character) are not.
     *
     * @return list<string>
     */
    public function findRemovals(string $html): array
    {
        $purifier = $this->purifier(true);
        $purifier->purify($html);
        $context = $purifier->context;
        $collector = $context instanceof HTMLPurifier_Context ? $context->get('ErrorCollector') : null;
        $errors = $collector instanceof HTMLPurifier_ErrorCollector ? $collector->getRaw() : [];
        if (!is_array($errors)) {
            $errors = [];
        }
        $removals = [];
        // HTMLPurifier drops classes off the allow-list without logging it.
        foreach ($this->classesNotAllowed($html) as $class) {
            $removals[sprintf('class %s is not on the allowed list', $class)] = true;
        }
        foreach ($errors as $error) {
            if (is_array($error) && ($error[1] ?? null) === E_ERROR && is_string($error[2] ?? null)) {
                $removals[$error[2]] = true;
            }
        }
        return array_keys($removals);
    }

    /**
     * Classes used in the HTML that are not on the allow-list, in order of first use.
     *
     * @return list<string>
     */
    private function classesNotAllowed(string $html): array
    {
        $allowed = array_flip(AllowedClasses::all());
        $document = \Dom\HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR);
        $found = [];
        foreach ($document->querySelectorAll('[class]') as $element) {
            $names = preg_split('/\s+/', trim($element->getAttribute('class') ?? ''), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($names === false ? [] : $names as $name) {
                if (!isset($allowed[$name])) {
                    $found[$name] = true;
                }
            }
        }
        // A class named like a number becomes an int key, so turn keys back into strings.
        return array_map(strval(...), array_keys($found));
    }

    private function purifier(bool $collectErrors): HTMLPurifier
    {
        $config = HTMLPurifier_Config::createDefault();
        $config->set('Core.Encoding', 'UTF-8');
        // The proof of concept doesn't cache HTMLPurifier's definitions.
        $config->set('Cache.DefinitionImpl', null);
        // HTMLPurifier only knows HTML 4 tags, so the HTML 5 ones are defined here.
        $config->set('HTML.DefinitionID', 'openemr-user-templates');
        $config->set('HTML.DefinitionRev', 2);
        $config->set('HTML.AllowedElements', self::ALLOWED_ELEMENTS);
        $config->set('HTML.AllowedAttributes', self::ALLOWED_ATTRIBUTES);
        // Only classes on the allow-list; others are dropped from the class attribute.
        $config->set('Attr.AllowedClasses', AllowedClasses::all());
        // No links to or resources from other sites, so a template can't send
        // patient data out in a URL.
        $config->set('URI.DisableExternal', true);
        $config->set('URI.DisableExternalResources', true);
        $config->set('Core.CollectErrors', $collectErrors);
        // Must come after every setting: HTMLPurifier locks the config here.
        $definition = $config->maybeGetRawHTMLDefinition();
        if ($definition instanceof HTMLPurifier_HTMLDefinition) {
            $definition->addElement('details', 'Block', 'Flow', 'Common', ['open' => 'Bool']);
            $definition->addElement('summary', 'Block', 'Flow', 'Common');
        }
        return new HTMLPurifier($config);
    }
}
