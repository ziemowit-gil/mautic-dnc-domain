<?php

declare(strict_types=1);

namespace MauticPlugin\MauticDncDomainBundle\Controller;

use Mautic\CoreBundle\Controller\CommonController;
use Mautic\CoreBundle\Helper\DateTimeHelper;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact;
use Mautic\LeadBundle\Model\LeadModel;
use MauticPlugin\MauticDncDomainBundle\Model\DncDomainModel;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

class DncDomainController extends CommonController
{
    private const CSRF_ID = 'mautic_dncdomain_remove';

    public function indexAction(Request $request, DncDomainModel $model, CsrfTokenManagerInterface $csrfTokenManager): Response
    {
        $ownerId = $this->resolveOwnerScope();
        if (false === $ownerId) {
            return $this->accessDenied();
        }

        $filters = $model->normalizeFilters($request->query->all());
        $query   = $model->filtersToQuery($filters);

        $limit = (int) $request->query->get('limit', 50);
        $limit = in_array($limit, DncDomainModel::LIMITS, true) ? $limit : 50;
        if (50 !== $limit) {
            $query['limit'] = $limit;
        }

        $counts     = $model->countRecords($filters, $ownerId);
        $totalPages = max(1, (int) ceil($counts['records'] / $limit));
        $page       = min($totalPages, max(1, (int) $request->query->get('page', 1)));

        $domains = $model->getDomainSummary($filters, $ownerId, 200);

        $records = array_map(
            fn (array $row): array => $this->presentRow($row),
            $model->getRecords($filters, $ownerId, $page, $limit)
        );

        $canEdit = $this->security->isGranted('lead:leads:editown') || $this->security->isGranted('lead:leads:editother');

        return $this->delegateView([
            'viewParameters' => [
                'filters'      => $filters,
                'query'        => $query,
                'limit'        => $limit,
                'limits'       => DncDomainModel::LIMITS,
                'page'         => $page,
                'totalPages'   => $totalPages,
                'counts'       => $counts,
                'domainCount'  => $model->countDomains($filters, $ownerId),
                'topDomains'   => array_slice($domains, 0, 20),
                'domainList'   => $domains,
                'records'      => $records,
                'reasons'      => DncDomainModel::REASONS,
                'channels'     => DncDomainModel::CHANNELS,
                'sorts'        => array_keys(DncDomainModel::SORTS),
                'canEdit'      => $canEdit,
                'csrfToken'    => $canEdit ? $csrfTokenManager->getToken(self::CSRF_ID)->getValue() : null,
                'ownScopeOnly' => null !== $ownerId,
            ],
            'contentTemplate' => '@MauticDncDomain/DncDomain/index.html.twig',
            'passthroughVars' => [
                'activeLink'    => '#mautic_dncdomain_index',
                'mauticContent' => 'dncdomain',
                'route'         => $this->generateUrl('mautic_dncdomain_index', $query + ($page > 1 ? ['page' => $page] : [])),
            ],
        ]);
    }

    public function exportAction(Request $request, DncDomainModel $model): Response
    {
        $ownerId = $this->resolveOwnerScope();
        if (false === $ownerId) {
            return $this->accessDenied();
        }

        $filters   = $model->normalizeFilters($request->query->all());
        $separator = ',' === $request->query->get('sep') ? ',' : ';';
        $translator = $this->translator;

        $filename = 'dnc-'.('' !== $filters['domain'] ? preg_replace('/[^a-z0-9.-]+/i', '_', ltrim($filters['domain'], '.')).'-' : '').date('Y-m-d-His').'.csv';

        $response = new StreamedResponse(function () use ($model, $filters, $ownerId, $separator, $translator): void {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // BOM, żeby Excel poprawnie odczytał UTF-8

            fputcsv($out, [
                $translator->trans('mautic.dncdomain.col.contact_id'),
                $translator->trans('mautic.dncdomain.col.email'),
                $translator->trans('mautic.dncdomain.col.firstname'),
                $translator->trans('mautic.dncdomain.col.lastname'),
                $translator->trans('mautic.dncdomain.col.domain'),
                $translator->trans('mautic.dncdomain.col.channel'),
                $translator->trans('mautic.dncdomain.col.reason'),
                $translator->trans('mautic.dncdomain.col.date_added'),
                $translator->trans('mautic.dncdomain.col.comments'),
            ], $separator, '"', '\\', "\r\n");

            foreach ($model->iterateRecords($filters, $ownerId) as $row) {
                $item = $this->presentRow($row);
                fputcsv($out, array_map(self::csvSafe(...), [
                    $item['leadId'],
                    $item['email'],
                    $item['firstname'],
                    $item['lastname'],
                    $item['domain'],
                    $item['channel'],
                    $translator->trans('mautic.dncdomain.reason.'.$item['reasonKey']),
                    $item['dateAdded'],
                    $item['comments'],
                ]), $separator, '"', '\\', "\r\n");
            }

            fclose($out);
        });

        $response->headers->set('Content-Type', 'text/csv; charset=UTF-8');
        $response->headers->set('Content-Disposition', $response->headers->makeDisposition('attachment', $filename));
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Content-Type-Options', 'nosniff');

        return $response;
    }

    public function removeAction(
        Request $request,
        DncDomainModel $model,
        DoNotContact $doNotContact,
        CsrfTokenManagerInterface $csrfTokenManager,
        int $dncId,
    ): Response {
        $filters  = $model->normalizeFilters($request->request->all());
        $redirect = $this->backToIndex($model, $filters, (int) $request->request->get('page', 1), (int) $request->request->get('limit', 50));

        $token = (string) $request->request->get('_token', '');
        if (!$csrfTokenManager->isTokenValid(new CsrfToken(self::CSRF_ID, $token))) {
            $this->addFlashMessage('mautic.dncdomain.flash.invalid_token', [], 'error');

            return $redirect;
        }

        $record = $model->findRecord($dncId);
        if (null === $record) {
            $this->addFlashMessage('mautic.dncdomain.flash.not_found', [], 'error');

            return $redirect;
        }

        /** @var LeadModel $leadModel */
        $leadModel = $this->getModel('lead');
        $lead      = $leadModel->getEntity($record['lead_id']);

        if (!$lead instanceof Lead
            || !$this->security->hasEntityAccess('lead:leads:editown', 'lead:leads:editother', $lead->getPermissionUser())
        ) {
            return $this->accessDenied();
        }

        // Model Mautica, a nie bezpośredni DELETE: zostaje wpis w historii kontaktu i działają zdarzenia.
        $doNotContact->removeDncForContact($lead->getId(), $record['channel'], true, $record['reason']);

        $this->addFlashMessage('mautic.dncdomain.flash.removed', [
            '%contact%' => $record['email'] ?: '#'.$record['lead_id'],
            '%channel%' => $record['channel'],
        ]);

        return $redirect;
    }

    /**
     * null = wszystkie kontakty, int = tylko kontakty właściciela, false = brak dostępu.
     */
    private function resolveOwnerScope(): int|false|null
    {
        if ($this->security->isGranted('lead:leads:viewother')) {
            return null;
        }

        if ($this->security->isGranted('lead:leads:viewown') && null !== $this->user) {
            return (int) $this->user->getId();
        }

        return false;
    }

    private function backToIndex(DncDomainModel $model, array $filters, int $page, int $limit): RedirectResponse
    {
        $query = $model->filtersToQuery($filters);
        if (in_array($limit, DncDomainModel::LIMITS, true) && 50 !== $limit) {
            $query['limit'] = $limit;
        }
        if ($page > 1) {
            $query['page'] = $page;
        }

        return $this->redirectToRoute('mautic_dncdomain_index', $query);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private function presentRow(array $row): array
    {
        $reason = (int) $row['reason'];

        $dateAdded = '';
        if (!empty($row['date_added'])) {
            $dateAdded = (new DateTimeHelper((string) $row['date_added'], 'Y-m-d H:i:s', 'UTC'))->toLocalString('Y-m-d H:i');
        }

        $email = (string) ($row['email'] ?? '');

        return [
            'dncId'     => (int) $row['dnc_id'],
            'leadId'    => (int) $row['lead_id'],
            'email'     => $email,
            'firstname' => (string) ($row['firstname'] ?? ''),
            'lastname'  => (string) ($row['lastname'] ?? ''),
            'domain'    => str_contains($email, '@') ? (string) $row['domain'] : '',
            'channel'   => (string) $row['channel'],
            'reason'    => $reason,
            'reasonKey' => DncDomainModel::REASONS[$reason] ?? 'other',
            'dateAdded' => $dateAdded,
            'comments'  => trim(strip_tags((string) ($row['comments'] ?? ''))),
        ];
    }

    /**
     * Ochrona przed wstrzykiwaniem formuł w arkuszu (CSV injection).
     */
    private static function csvSafe(mixed $value): string
    {
        $value = (string) $value;

        return '' !== $value && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
