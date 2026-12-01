<?php

/**
 * Twig's ~ operator, with the result's length checked.
 *
 * TemplateLimitsNodeVisitor puts this node in place of every ~ in an
 * admin-uploaded template, so a template cannot grow a string without limit
 * (for example {% set s = s ~ s %} in a loop) before any output is written.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher
 * @copyright Copyright (c) 2026 David Eschelbacher
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\UserTemplates\Twig;

use OpenEMR\UserTemplates\SandboxedTemplateRenderer;
use OpenEMR\UserTemplates\TemplateOutputTooLargeException;
use Twig\Compiler;
use Twig\Node\Expression\AbstractExpression;

final class BoundedConcatExpression extends AbstractExpression
{
    public function __construct(AbstractExpression $left, AbstractExpression $right, int $lineno)
    {
        parent::__construct(['left' => $left, 'right' => $right], [], $lineno);
    }

    public function compile(Compiler $compiler): void
    {
        $compiler
            ->raw('\\' . self::class . '::join(')
            ->subcompile($this->getNode('left'))
            ->raw(', ')
            ->subcompile($this->getNode('right'))
            ->raw(')');
    }

    /**
     * @throws TemplateOutputTooLargeException when the joined string is longer than the output limit
     */
    public static function join(mixed $left, mixed $right): string
    {
        $joined = self::text($left) . self::text($right);
        if (strlen($joined) > SandboxedTemplateRenderer::MAX_OUTPUT_BYTES) {
            throw new TemplateOutputTooLargeException('The template built a string longer than the output limit');
        }
        return $joined;
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            is_string($value) => $value,
            is_int($value), is_float($value) => (string) $value,
            is_bool($value) => $value ? '1' : '',
            $value === null => '',
            default => throw new \UnexpectedValueException('Only plain values can be joined with ~'),
        };
    }
}
