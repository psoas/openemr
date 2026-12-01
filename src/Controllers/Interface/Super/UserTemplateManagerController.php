<?php

/**
 * Template manager: lets an administrator replace a dashboard card with a
 * sandboxed Twig template.
 *
 * An admin can keep several named templates for the card and picks which
 * one is active. Each template is edited, checked against the dataset's
 * field list, previewed with made-up data, saved as a draft and published.
 * Staff see the active template's published version; "Use the core card"
 * goes back to the card OpenEMR ships, keeping the templates saved.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher
 * @copyright Copyright (c) 2026 David Eschelbacher
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Controllers\Interface\Super;

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\UserTemplates\Dataset\DashboardCardDataset;
use OpenEMR\UserTemplates\SandboxedTemplateRenderer;
use OpenEMR\UserTemplates\ScanResult;
use OpenEMR\UserTemplates\TemplateFieldScanner;
use OpenEMR\UserTemplates\TemplateOutputTooLargeException;
use OpenEMR\UserTemplates\TemplateStatus;
use OpenEMR\UserTemplates\UserTemplate;
use OpenEMR\UserTemplates\UserTemplateRepository;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Twig\Environment;
use Twig\Error\Error as TwigError;

final readonly class UserTemplateManagerController
{
    public const TEMPLATE = 'super/user_templates.html.twig';

    /** The only card the proof of concept can replace. */
    public const SLOT = 'demographics';

    /**
     * Template types for the type menu. Only the Demographics card is built;
     * the schedule windows come with the Visit List project.
     */
    private const TEMPLATE_TYPES = [
        ['value' => 'demographics', 'label' => 'Demographics', 'available' => true],
        ['value' => 'daily_schedule', 'label' => 'Daily Schedule', 'available' => false],
        ['value' => 'total_schedule', 'label' => 'Total Schedule', 'available' => false],
    ];

    /** Longest template name, matching user_templates.name. */
    private const MAX_NAME_LENGTH = 100;

    public function __construct(
        private UserTemplateRepository $repository,
        private DashboardCardDataset $dataset,
        private TemplateFieldScanner $scanner,
        private SandboxedTemplateRenderer $renderer,
        private Environment $twig,
        private SessionInterface $session,
        private LoggerInterface $logger,
        private EventAuditLogger $auditLogger,
        private string $themeStylesheet,
        private bool $featureEnabled,
    ) {
    }

    public function dispatchAction(Request $request): Response
    {
        if (!AclMain::aclCheckCore('admin', 'super')) {
            AccessDeniedHelper::denyWithTemplate(
                'ACL check failed for admin/super: Template Manager',
                xl('Template Manager')
            );
        }

        $scope = $this->dataset->scope();
        $source = null;
        $scan = null;
        $message = null;
        $selected = $request->query->getString('template');

        if ($request->getMethod() === 'POST') {
            if (!CsrfUtils::verifyCsrfToken($request->request->getString('csrf_token_form'), $this->session)) {
                CsrfUtils::csrfNotVerified();
            }
            $action = $request->request->getString('action');
            $selected = $request->request->getString('template_name');
            $source = $request->request->getString('source');
            if (strlen($source) > SandboxedTemplateRenderer::MAX_SOURCE_BYTES) {
                $message = xl('The template is too large.');
                $source = substr($source, 0, SandboxedTemplateRenderer::MAX_SOURCE_BYTES);
            } else {
                [$scan, $message, $selected] = match ($action) {
                    'check' => [$this->scanner->scan($source, $this->dataset), null, $selected],
                    'save_draft' => [...$this->saveDraft($selected, $source), $selected],
                    'save_as_new' => $this->saveAsNew(trim($request->request->getString('new_name')), $source, $selected),
                    'publish' => [...$this->publish($request->request->getInt('draft_id')), $selected],
                    'activate' => [...$this->activate($selected), $selected],
                    'revert' => [...$this->revert(), $selected],
                    'restore' => [...$this->restore($request->request->getInt('version_id'), $selected), $selected],
                    default => [null, null, $selected],
                };
                if (in_array($action, ['activate', 'revert', 'restore'], true)) {
                    // Those buttons don't send the editor; show the saved source.
                    $source = null;
                }
            }
        }

        $names = $this->repository->listNames($scope, self::SLOT);
        $active = $this->repository->findActive($scope, self::SLOT);
        if (!in_array($selected, $names, true)) {
            $selected = $active->name ?? $names[0] ?? '';
        }
        $published = $selected === '' ? null : $this->repository->findPublished($scope, self::SLOT, $selected);
        $draft = $selected === '' ? null : $this->repository->findPendingDraft($scope, self::SLOT, $selected);
        $source ??= $draft->source ?? $published->source ?? self::starterTemplate();
        $versions = $selected === '' ? [] : $this->repository->listVersions($scope, self::SLOT, $selected);
        $scan ??= $this->scanner->scan($source, $this->dataset);

        $templates = [];
        foreach ($names as $name) {
            $namePublished = $this->repository->findPublished($scope, self::SLOT, $name);
            $nameDraft = $this->repository->findPendingDraft($scope, self::SLOT, $name);
            $templates[] = [
                'name' => $name,
                'active' => $namePublished !== null && $namePublished->isActive,
                'published' => $namePublished === null ? null : self::describe($namePublished),
                'draft' => $nameDraft === null ? null : self::describe($nameDraft),
            ];
        }

        return new Response(
            $this->twig->render(self::TEMPLATE, [
                'csrfToken' => CsrfUtils::collectCsrfToken($this->session),
                'featureEnabled' => $this->featureEnabled,
                'slot' => self::SLOT,
                'templateTypes' => self::TEMPLATE_TYPES,
                'templateType' => self::SLOT,
                'templates' => $templates,
                'activeName' => $active?->name,
                'selected' => $selected,
                'source' => $source,
                'message' => $message,
                'published' => $published === null ? null : self::describe($published),
                'draft' => $draft === null ? null : self::describe($draft),
                'versions' => array_map(
                    static fn(UserTemplate $version): array => self::describe($version) + [
                        'status' => $version->status->value,
                        'active' => $version->isActive,
                    ],
                    $versions
                ),
                'issues' => array_map(
                    static fn($issue): array => ['message' => $issue->message, 'line' => $issue->line],
                    $scan->issues
                ),
                'fields' => array_map(
                    fn($field): array => [
                        'used' => in_array($field->name, $scan->usedFields, true),
                        'name' => $this->dataset->rootName() . '.' . $field->name,
                        'label' => $field->label,
                        'type' => $field->type->name,
                        'sample' => self::sampleText($this->dataset->sample()[$field->name] ?? null),
                    ],
                    $this->dataset->fields()
                ),
                'previewDocument' => $scan->isValid() ? $this->previewDocument($source) : null,
                'datasetVersion' => $this->dataset->version(),
            ]),
            Response::HTTP_OK,
            ['Content-Type' => 'text/html; charset=utf-8']
        );
    }

    /**
     * @return array{ScanResult, string}
     */
    private function saveDraft(string $name, string $source): array
    {
        $scan = $this->scanner->scan($source, $this->dataset);
        if ($name === '' || !$this->repository->nameExists($this->dataset->scope(), self::SLOT, $name)) {
            return [$scan, xl('Choose a template first, or save this one as a new template.')];
        }
        if (!$scan->isValid()) {
            return [$scan, xl('Fix the problems below before saving.')];
        }
        $this->insertDraft($name, $source, $scan);
        return [$scan, xl('Draft saved. Staff still see the current card until you publish.')];
    }

    /**
     * @return array{ScanResult, string, string} the scan, a message and the template to show
     */
    private function saveAsNew(string $name, string $source, string $current): array
    {
        $scan = $this->scanner->scan($source, $this->dataset);
        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            return [$scan, xl('Give the new template a name of up to 100 characters.'), $current];
        }
        if ($this->repository->nameExists($this->dataset->scope(), self::SLOT, $name)) {
            return [$scan, xl('A template with that name already exists.'), $current];
        }
        if (!$scan->isValid()) {
            return [$scan, xl('Fix the problems below before saving.'), $current];
        }
        $this->insertDraft($name, $source, $scan);
        return [$scan, xl('New template saved as a draft. Publish it, then check Active to show it on the dashboard.'), $name];
    }

    private function insertDraft(string $name, string $source, ScanResult $scan): void
    {
        $this->repository->saveDraft(
            $this->dataset->scope(),
            self::SLOT,
            $name,
            $source,
            $scan->usedFields,
            $this->dataset->version(),
            $this->currentUserId(),
        );
    }

    /**
     * @return array{?ScanResult, string}
     */
    private function publish(int $draftId): array
    {
        $draft = $this->repository->find($draftId);
        if ($draft === null || $draft->slot !== self::SLOT || $draft->status !== TemplateStatus::Draft) {
            return [null, xl('That draft no longer exists.')];
        }
        // Check again: the dataset may have changed since the draft was saved.
        $scan = $this->scanner->scan($draft->source, $this->dataset);
        if (!$scan->isValid()) {
            return [$scan, xl('The draft no longer passes the check, so it was not published.')];
        }
        $this->repository->publish($draft);
        $this->logger->info('Dashboard template published', ['template_id' => $draft->id, 'slot' => $draft->slot, 'name' => $draft->name]);
        $active = $this->repository->findActive($this->dataset->scope(), self::SLOT);
        $this->audit(sprintf(
            'Dashboard template "%s" version #%d published for the %s card%s',
            $draft->name,
            $draft->id,
            self::SLOT,
            $active?->id === $draft->id ? '; it is the active template, so the dashboard now shows it' : ''
        ));
        return [$scan, $active?->id === $draft->id
            ? xl('Published. The dashboard now uses this version.')
            : xl('Published. Check Active to show it on the dashboard.')];
    }

    /**
     * @return array{null, string}
     */
    private function activate(string $name): array
    {
        $published = $this->repository->findPublished($this->dataset->scope(), self::SLOT, $name);
        if ($published === null) {
            return [null, xl('Publish the template before checking Active.')];
        }
        $previous = $this->repository->findActive($this->dataset->scope(), self::SLOT);
        $this->repository->activate($published);
        $this->logger->info('Dashboard template made active', ['template_id' => $published->id, 'slot' => self::SLOT, 'name' => $name]);
        $this->audit(sprintf(
            'Dashboard template "%s" version #%d made active for the %s card (was: %s)',
            $name,
            $published->id,
            self::SLOT,
            $previous === null ? 'the core card' : sprintf('"%s" version #%d', $previous->name, $previous->id)
        ));
        return [null, xl('The dashboard now uses this template.')];
    }

    /**
     * @return array{null, string}
     */
    private function revert(): array
    {
        $previous = $this->repository->findActive($this->dataset->scope(), self::SLOT);
        $this->repository->deactivate($this->dataset->scope(), self::SLOT);
        $this->logger->info('Dashboard templates deactivated; core card restored', ['slot' => self::SLOT]);
        if ($previous !== null) {
            $this->audit(sprintf(
                'Dashboard template "%s" version #%d deactivated; the %s card is the core card again',
                $previous->name,
                $previous->id,
                self::SLOT
            ));
        }
        return [null, xl('The dashboard uses the core card again. Your templates are still saved.')];
    }

    /**
     * @return array{?ScanResult, string}
     */
    private function restore(int $versionId, string $name): array
    {
        $version = $this->repository->find($versionId);
        if (
            $version === null
            || $version->slot !== self::SLOT
            || $version->name !== $name
            || $version->status !== TemplateStatus::Retired
        ) {
            return [null, xl('That version can no longer be restored.')];
        }
        // Check again: the dataset or the limits may have changed since it was published.
        $scan = $this->scanner->scan($version->source, $this->dataset);
        if (!$scan->isValid()) {
            return [$scan, xl('That version no longer passes the check, so it was not restored.')];
        }
        $newId = $this->repository->restore($version, $this->currentUserId());
        $this->logger->info('Dashboard template version restored', ['template_id' => $newId, 'restored_from' => $version->id, 'name' => $name]);
        $active = $this->repository->findActive($this->dataset->scope(), self::SLOT);
        $this->audit(sprintf(
            'Dashboard template "%s" version #%d restored as version #%d for the %s card%s',
            $name,
            $version->id,
            $newId,
            self::SLOT,
            $active?->id === $newId ? '; it is the active template, so the dashboard now shows it' : ''
        ));
        return [$scan, $active?->id === $newId
            ? xl('Restored and published. The dashboard now uses this version.')
            : xl('Restored and published. Check Active to show it on the dashboard.')];
    }

    /**
     * Record a change to what the dashboard shows in the audit log, as an
     * administration change made by the signed-in user.
     */
    private function audit(string $comment): void
    {
        $user = $this->session->get('authUser');
        $group = $this->session->get('authProvider');
        $this->auditLogger->newEvent(
            'security-administration-update',
            is_string($user) ? $user : '',
            is_string($group) ? $group : '',
            1,
            $comment
        );
    }

    /**
     * A full HTML page for the preview frame. The frame is sandboxed with no
     * scripts allowed, and the page carries its own content security policy.
     */
    private function previewDocument(string $source): ?string
    {
        try {
            $body = $this->renderer->render($source, [$this->dataset->rootName() => $this->dataset->sample()]);
        } catch (TwigError | TemplateOutputTooLargeException $e) {
            $this->logger->warning('Template preview failed', ['exception' => $e]);
            return null;
        }
        return '<!doctype html><html><head><meta charset="utf-8">'
            . '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; '
            . 'style-src \'self\' http: https: \'unsafe-inline\'; font-src \'self\' http: https: data:; img-src data:">'
            . '<link rel="stylesheet" href="' . attr($this->themeStylesheet) . '">'
            . '</head><body class="bg-white p-2"><section class="card"><div class="card-body p-1">'
            . '<div class="clearfix pt-2">' . $body . '</div></div></section></body></html>';
    }

    private function currentUserId(): int
    {
        $id = filter_var($this->session->get('authUserID'), FILTER_VALIDATE_INT);
        if (!is_int($id)) {
            throw new \LogicException('No signed-in user');
        }
        return $id;
    }

    /**
     * @return array{id: int, by: string, at: string, usedFields: list<string>}
     */
    private static function describe(UserTemplate $template): array
    {
        return [
            'id' => $template->id,
            'by' => $template->createdByName,
            'at' => $template->createdAt->format('Y-m-d H:i'),
            'usedFields' => $template->usedFields,
        ];
    }

    private static function sampleText(string|int|float|bool|null $value): string
    {
        return match (true) {
            $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            default => (string) $value,
        };
    }

    private static function starterTemplate(): string
    {
        return <<<'TWIG'
<div class="container-fluid small">
  <div class="d-flex justify-content-between align-items-center mb-2">
    <div>
      <strong class="h6 mb-0">{{ patient.full_name }}</strong>
      <span class="text-muted ml-1">{{ patient.age }} yrs &middot; {{ patient.sex }}</span>
    </div>
    {% if patient.portal_enabled %}
      <span class="badge badge-success">Portal</span>
    {% endif %}
  </div>
  <div class="row">
    <div class="col-4 text-muted">DOB</div>
    <div class="col-8">{{ patient.dob|date('m/d/Y') }} &middot; MRN {{ patient.mrn|default('none') }}</div>
    <div class="col-4 text-muted">Cell</div>
    <div class="col-8">{{ patient.phone_cell|phone|default('none') }}</div>
    <div class="col-4 text-muted">Email</div>
    <div class="col-8">{{ patient.email|default('none') }}</div>
    <div class="col-4 text-muted">Language</div>
    <div class="col-8">
      {{ patient.language|default('Not recorded') }}
      {% if patient.interpreter_needed == 'Yes' %}<span class="badge badge-warning">Interpreter</span>{% endif %}
    </div>
    <div class="col-4 text-muted">PCP</div>
    <div class="col-8">{{ patient.pcp|default('none') }}</div>
    <div class="col-4 text-muted">Pharmacy</div>
    <div class="col-8">{{ patient.pharmacy|default('none') }}</div>
    <div class="col-4 text-muted">Insurance</div>
    <div class="col-8">{{ patient.primary_insurance|default('Self-pay') }}</div>
    <div class="col-4 text-muted">Next visit</div>
    <div class="col-8">{{ patient.next_appointment ? patient.next_appointment|date('D m/d g:i A') : 'none scheduled' }}</div>
    {% if patient.balance is not null and patient.balance > 0 %}
      <div class="col-4 text-muted">Balance</div>
      <div class="col-8 text-danger">${{ patient.balance|number_format(2) }}</div>
    {% endif %}
  </div>
</div>
TWIG;
    }
}
