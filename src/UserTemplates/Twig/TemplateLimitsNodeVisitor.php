<?php

/**
 * Limits applied to every admin-uploaded template when Twig compiles it.
 *
 * The output size limit in SandboxedTemplateRenderer only sees what a
 * template writes. These limits stop a template from using memory or time
 * before it writes anything:
 *  - every ~ becomes BoundedConcatExpression, so no string grows past the
 *    output limit;
 *  - ranges such as 1..1000000 are refused (the range function is already
 *    outside the sandbox allow-list);
 *  - for loops may be nested at most MAX_LOOP_DEPTH deep;
 *  - number_format's decimals must be a small number written in the template.
 *
 * Because they run at compile time, they hold on the dashboard as well as in
 * the manager's check, for every branch of the template, whatever the data.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher
 * @copyright Copyright (c) 2026 David Eschelbacher
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\UserTemplates\Twig;

use Twig\Environment;
use Twig\Error\SyntaxError;
use Twig\Node\Expression\AbstractExpression;
use Twig\Node\Expression\Binary\ConcatBinary;
use Twig\Node\Expression\Binary\RangeBinary;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\FilterExpression;
use Twig\Node\ForNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\NodeVisitor\NodeVisitorInterface;

final class TemplateLimitsNodeVisitor implements NodeVisitorInterface
{
    public const MAX_LOOP_DEPTH = 2;

    public const MAX_DECIMALS = 6;

    private int $loopDepth = 0;

    public function enterNode(Node $node, Environment $env): Node
    {
        if ($node instanceof ModuleNode) {
            $this->loopDepth = 0;
        }
        if ($node instanceof RangeBinary) {
            throw $this->error('Ranges such as 1..10 are not allowed', $node);
        }
        if ($node instanceof ForNode) {
            $this->loopDepth++;
            if ($this->loopDepth > self::MAX_LOOP_DEPTH) {
                throw $this->error(sprintf('Loops may be nested at most %d deep', self::MAX_LOOP_DEPTH), $node);
            }
        }
        if ($node instanceof FilterExpression && $node->getAttribute('name') === 'number_format') {
            $this->checkDecimals($node);
        }
        return $node;
    }

    public function leaveNode(Node $node, Environment $env): Node
    {
        if ($node instanceof ForNode) {
            $this->loopDepth--;
        }
        if ($node instanceof ConcatBinary) {
            $left = $node->getNode('left');
            $right = $node->getNode('right');
            if ($left instanceof AbstractExpression && $right instanceof AbstractExpression) {
                return new BoundedConcatExpression($left, $right, $node->getTemplateLine());
            }
        }
        return $node;
    }

    public function getPriority(): int
    {
        return 0;
    }

    private function checkDecimals(FilterExpression $node): void
    {
        $arguments = iterator_to_array($node->getNode('arguments'), false);
        if ($arguments === []) {
            return;
        }
        $decimals = $arguments[0];
        $value = $decimals instanceof ConstantExpression ? $decimals->getAttribute('value') : null;
        if (!is_int($value) || $value < 0 || $value > self::MAX_DECIMALS) {
            throw $this->error(sprintf('number_format decimals must be a number from 0 to %d', self::MAX_DECIMALS), $node);
        }
    }

    private function error(string $message, Node $node): SyntaxError
    {
        return new SyntaxError($message, $node->getTemplateLine(), $node->getSourceContext());
    }
}
