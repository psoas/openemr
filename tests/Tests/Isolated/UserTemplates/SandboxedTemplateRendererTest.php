<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher
 * @copyright Copyright (c) 2026 David Eschelbacher
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\UserTemplates;

use OpenEMR\UserTemplates\SandboxedTemplateRenderer;
use OpenEMR\UserTemplates\TemplateOutputTooLargeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Twig\Error\Error as TwigError;
use Twig\Error\RuntimeError;
use Twig\Error\SyntaxError;
use Twig\Sandbox\SecurityError;

final class SandboxedTemplateRendererTest extends TestCase
{
    public function testRendersFieldsFromPlainData(): void
    {
        $html = (new SandboxedTemplateRenderer())->render(
            '<b>{{ patient.full_name|upper }}</b> {{ patient.dob|date("m/d/Y") }}',
            ['patient' => ['full_name' => 'Ann Sample', 'dob' => '1958-03-14']]
        );

        $this->assertSame('<b>ANN SAMPLE</b> 03/14/1958', $html);
    }

    public function testEscapesValuesAsHtml(): void
    {
        $html = (new SandboxedTemplateRenderer())->render(
            '<p>{{ patient.full_name }}</p>',
            ['patient' => ['full_name' => '<script>alert(1)</script>']]
        );

        $this->assertSame('<p>&lt;script&gt;alert(1)&lt;/script&gt;</p>', $html);
    }

    public function testCleansHtmlWrittenInTheTemplate(): void
    {
        $html = (new SandboxedTemplateRenderer())->render(
            '<p onclick="alert(1)">{{ patient.full_name }}</p><script>alert(2)</script>',
            ['patient' => ['full_name' => 'Ann']]
        );

        $this->assertSame('<p>Ann</p>', $html);
    }

    #[DataProvider('blockedTemplateProvider')]
    public function testBlocksWhatThePolicyDoesNotAllow(string $source): void
    {
        $this->expectException(SecurityError::class);

        (new SandboxedTemplateRenderer())->render($source, ['patient' => ['full_name' => 'Ann']]);
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function blockedTemplateProvider(): array
    {
        return [
            'raw filter' => ['{{ patient.full_name|raw }}'],
            'include tag' => ['{% include "other.twig" %}'],
            'source function' => ['{{ source("/etc/passwd") }}'],
            'attribute function' => ['{{ attribute(patient, "full_name") }}'],
            'macro tag' => ['{% macro x() %}{% endmacro %}'],
            'map filter with arrow' => ['{{ [1]|map(v => v)|length }}'],
        ];
    }

    public function testReportsSyntaxErrorsWithTheLine(): void
    {
        try {
            (new SandboxedTemplateRenderer())->compile("line one\n{% if %}");
            $this->fail('Expected a syntax error');
        } catch (TwigError $e) {
            $this->assertSame(2, $e->getTemplateLine());
        }
    }

    public function testJoinsStringsWithTheTilde(): void
    {
        $html = (new SandboxedTemplateRenderer())->render(
            '{{ patient.full_name ~ " (" ~ patient.age ~ ")" }} {{ "Hi #{patient.full_name}" }}',
            ['patient' => ['full_name' => 'Ann', 'age' => 67]]
        );

        $this->assertSame('Ann (67) Hi Ann', $html);
    }

    public function testStopsAStringGrowingPastTheLimitBeforeAnyOutput(): void
    {
        try {
            (new SandboxedTemplateRenderer())->render(
                '{% set s = "xxxxxxxxxx" %}{% for a in patient %}{% for b in patient %}{% set s = s ~ s %}{% endfor %}{% endfor %}{{ s|length }}',
                ['patient' => array_fill_keys(range('a', 't'), 'v')]
            );
            $this->fail('A string past the limit was built');
        } catch (RuntimeError $e) {
            $this->assertInstanceOf(TemplateOutputTooLargeException::class, $e->getPrevious());
        }
    }

    public function testStopsOutputAsSoonAsItPassesTheLimit(): void
    {
        $this->expectException(TemplateOutputTooLargeException::class);

        (new SandboxedTemplateRenderer())->render(
            '{% for a in patient %}{% for b in patient %}' . str_repeat('<p>' . str_repeat('x', 70) . '</p>', 60) . '{% endfor %}{% endfor %}',
            ['patient' => array_fill_keys(range('a', 't'), 'v')]
        );
    }

    public function testRefusesSourceLongerThanTheLimit(): void
    {
        $this->expectException(TemplateOutputTooLargeException::class);

        (new SandboxedTemplateRenderer())->render(str_repeat('x', SandboxedTemplateRenderer::MAX_SOURCE_BYTES + 1), []);
    }

    #[DataProvider('limitProvider')]
    public function testRefusesWhatCouldUseUnboundedTimeOrMemory(string $source, string $message): void
    {
        try {
            (new SandboxedTemplateRenderer())->render($source, ['patient' => ['age' => 67]]);
            $this->fail('The template was rendered');
        } catch (SyntaxError $e) {
            $this->assertSame($message, $e->getRawMessage());
        }
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function limitProvider(): array
    {
        return [
            'range' => ['{% for i in 1..1000000 %}x{% endfor %}', 'Ranges such as 1..10 are not allowed'],
            'three nested loops' => [
                '{% for a in patient %}{% for b in patient %}{% for c in patient %}x{% endfor %}{% endfor %}{% endfor %}',
                'Loops may be nested at most 2 deep',
            ],
            'huge decimals' => ['{{ patient.age|number_format(100000000) }}', 'number_format decimals must be a number from 0 to 6'],
            'decimals from data' => ['{{ patient.age|number_format(patient.age) }}', 'number_format decimals must be a number from 0 to 6'],
        ];
    }

    #[DataProvider('phoneProvider')]
    public function testFormatsPhoneNumbers(string $input, string $expected): void
    {
        $this->assertSame($expected, SandboxedTemplateRenderer::formatPhone($input));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function phoneProvider(): array
    {
        return [
            'ten digits' => ['5555550142', '(555) 555-0142'],
            'with country code' => ['1-555-555-0142', '(555) 555-0142'],
            'already formatted' => ['(555) 555-0142', '(555) 555-0142'],
            'not a US number' => ['+44 20 7946 0958', '+44 20 7946 0958'],
        ];
    }
}
