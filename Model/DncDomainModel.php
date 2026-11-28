<?php

declare(strict_types=1);

namespace MauticPlugin\MauticDncDomainBundle\Model;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Query\QueryBuilder;

/**
 * Odczyt wpisów Do Not Contact (tabela lead_donotcontact) z podziałem na domeny e-mail.
 *
 * Wszystko idzie przez Doctrine DBAL z parametrami — żadna wartość z żądania
 * nie trafia do SQL bezpośrednio.
 */
class DncDomainModel
{
    public const REASON_UNSUBSCRIBED = 1;
    public const REASON_BOUNCED      = 2;
    public const REASON_MANUAL       = 3;

    public const REASONS = [
        self::REASON_UNSUBSCRIBED => 'unsubscribed',
        self::REASON_BOUNCED      => 'bounced',
        self::REASON_MANUAL       => 'manual',
    ];

    public const CHANNELS = ['email', 'sms'];

    public const SORTS = [
        'date_desc' => [['dnc.date_added', 'DESC'], ['dnc.id', 'DESC']],
        'date_asc'  => [['dnc.date_added', 'ASC'], ['dnc.id', 'ASC']],
        'email'     => [['l.email', 'ASC'], ['dnc.id', 'ASC']],
        'domain'    => [['domain', 'ASC'], ['l.email', 'ASC'], ['dnc.id', 'ASC']],
    ];

    public const LIMITS = [25, 50, 100, 250];

    private const DOMAIN_EXPR = "LOWER(SUBSTRING_INDEX(l.email, '@', -1))";

    public function __construct(private Connection $connection)
    {
    }

    /**
     * Zamienia surowe parametry żądania na bezpieczny zestaw filtrów.
     * Nieznane wartości są pomijane (filtr = „wszystkie”).
     *
     * @param array<string, mixed> $input
     *
     * @return array{domain: string, reason: int|null, channel: string|null, q: string, sort: string}
     */
    public function normalizeFilters(array $input): array
    {
        $domain = mb_strtolower(trim((string) ($input['domain'] ?? '')));
        $domain = ltrim($domain, '@');
        if ('' !== $domain && !preg_match('/^\.?[\p{L}\p{N}][\p{L}\p{N}.-]{0,252}$/u', $domain)) {
            $domain = '';
        }

        $reason = (int) ($input['reason'] ?? 0);
        $reason = isset(self::REASONS[$reason]) ? $reason : null;

        $channel = (string) ($input['channel'] ?? '');
        $channel = in_array($channel, self::CHANNELS, true) ? $channel : null;

        $q = trim((string) ($input['q'] ?? ''));
        $q = mb_substr($q, 0, 100);

        $sort = (string) ($input['sort'] ?? '');
        $sort = isset(self::SORTS[$sort]) ? $sort : 'date_desc';

        return [
            'domain'  => $domain,
            'reason'  => $reason,
            'channel' => $channel,
            'q'       => $q,
            'sort'    => $sort,
        ];
    }

    /**
     * Filtry w postaci parametrów adresu (bez pustych i domyślnych wartości).
     *
     * @param array{domain: string, reason: int|null, channel: string|null, q: string, sort: string} $filters
     *
     * @return array<string, string|int>
     */
    public function filtersToQuery(array $filters): array
    {
        $query = [];
        if ('' !== $filters['domain']) {
            $query['domain'] = $filters['domain'];
        }
        if (null !== $filters['reason']) {
            $query['reason'] = $filters['reason'];
        }
        if (null !== $filters['channel']) {
            $query['channel'] = $filters['channel'];
        }
        if ('' !== $filters['q']) {
            $query['q'] = $filters['q'];
        }
        if ('date_desc' !== $filters['sort']) {
            $query['sort'] = $filters['sort'];
        }

        return $query;
    }

    /**
     * Najczęstsze domeny wśród wpisów DNC (filtr domeny celowo pominięty,
     * żeby można było przełączać się między domenami).
     *
     * @return list<array{domain: string, total: int, unsubscribed: int, bounced: int, manual: int}>
     */
    public function getDomainSummary(array $filters, ?int $ownerId, int $limit = 20): array
    {
        $qb = $this->baseQuery($filters, $ownerId, false)
            ->select(
                self::DOMAIN_EXPR.' AS domain',
                'COUNT(*) AS total',
                'SUM(CASE WHEN dnc.reason = '.self::REASON_UNSUBSCRIBED.' THEN 1 ELSE 0 END) AS unsubscribed',
                'SUM(CASE WHEN dnc.reason = '.self::REASON_BOUNCED.' THEN 1 ELSE 0 END) AS bounced',
                'SUM(CASE WHEN dnc.reason = '.self::REASON_MANUAL.' THEN 1 ELSE 0 END) AS manual'
            )
            ->andWhere("l.email IS NOT NULL AND l.email LIKE '%@%'")
            ->groupBy('domain')
            ->orderBy('total', 'DESC')
            ->addOrderBy('domain', 'ASC')
            ->setMaxResults(max(1, $limit));

        return array_map(
            static fn (array $row): array => [
                'domain'       => (string) $row['domain'],
                'total'        => (int) $row['total'],
                'unsubscribed' => (int) $row['unsubscribed'],
                'bounced'      => (int) $row['bounced'],
                'manual'       => (int) $row['manual'],
            ],
            $qb->executeQuery()->fetchAllAssociative()
        );
    }

    /**
     * Liczba różnych domen (bez filtra domeny).
     */
    public function countDomains(array $filters, ?int $ownerId): int
    {
        $qb = $this->baseQuery($filters, $ownerId, false)
            ->select('COUNT(DISTINCT '.self::DOMAIN_EXPR.')')
            ->andWhere("l.email IS NOT NULL AND l.email LIKE '%@%'");

        return (int) $qb->executeQuery()->fetchOne();
    }

    /**
     * Liczba wpisów i kontaktów po wszystkich filtrach.
     *
     * @return array{records: int, contacts: int}
     */
    public function countRecords(array $filters, ?int $ownerId): array
    {
        $row = $this->baseQuery($filters, $ownerId, true)
            ->select('COUNT(*) AS records', 'COUNT(DISTINCT dnc.lead_id) AS contacts')
            ->executeQuery()
            ->fetchAssociative();

        return [
            'records'  => (int) ($row['records'] ?? 0),
            'contacts' => (int) ($row['contacts'] ?? 0),
        ];
    }

    /**
     * Strona wyników.
     *
     * @return list<array<string, mixed>>
     */
    public function getRecords(array $filters, ?int $ownerId, int $page, int $limit): array
    {
        $qb = $this->recordsQuery($filters, $ownerId)
            ->setFirstResult(max(0, ($page - 1) * $limit))
            ->setMaxResults($limit);

        return $qb->executeQuery()->fetchAllAssociative();
    }

    /**
     * Wszystkie pasujące wpisy porcjami (do eksportu, bez ładowania całości do pamięci).
     *
     * @return \Generator<array<string, mixed>>
     */
    public function iterateRecords(array $filters, ?int $ownerId, int $chunk = 1000): \Generator
    {
        $offset = 0;
        do {
            $rows = $this->recordsQuery($filters, $ownerId)
                ->setFirstResult($offset)
                ->setMaxResults($chunk)
                ->executeQuery()
                ->fetchAllAssociative();

            foreach ($rows as $row) {
                yield $row;
            }
            $offset += $chunk;
        } while (count($rows) === $chunk);
    }

    /**
     * Jeden wpis DNC (do akcji przywracania).
     *
     * @return array{id: int, lead_id: int, channel: string, reason: int, email: string|null}|null
     */
    public function findRecord(int $dncId): ?array
    {
        $row = $this->connection->createQueryBuilder()
            ->select('dnc.id', 'dnc.lead_id', 'dnc.channel', 'dnc.reason', 'l.email')
            ->from($this->table('lead_donotcontact'), 'dnc')
            ->innerJoin('dnc', $this->table('leads'), 'l', 'l.id = dnc.lead_id')
            ->where('dnc.id = :id')
            ->setParameter('id', $dncId)
            ->executeQuery()
            ->fetchAssociative();

        if (false === $row) {
            return null;
        }

        return [
            'id'      => (int) $row['id'],
            'lead_id' => (int) $row['lead_id'],
            'channel' => (string) $row['channel'],
            'reason'  => (int) $row['reason'],
            'email'   => null !== $row['email'] ? (string) $row['email'] : null,
        ];
    }

    private function recordsQuery(array $filters, ?int $ownerId): QueryBuilder
    {
        $qb = $this->baseQuery($filters, $ownerId, true)
            ->select(
                'dnc.id AS dnc_id',
                'dnc.lead_id',
                'dnc.reason',
                'dnc.channel',
                'dnc.channel_id',
                'dnc.date_added',
                'dnc.comments',
                'l.email',
                'l.firstname',
                'l.lastname',
                'l.owner_id',
                self::DOMAIN_EXPR.' AS domain'
            );

        $first = true;
        foreach (self::SORTS[$filters['sort']] ?? self::SORTS['date_desc'] as [$column, $direction]) {
            $first ? $qb->orderBy($column, $direction) : $qb->addOrderBy($column, $direction);
            $first = false;
        }

        return $qb;
    }

    private function baseQuery(array $filters, ?int $ownerId, bool $withDomain): QueryBuilder
    {
        $qb = $this->connection->createQueryBuilder()
            ->from($this->table('lead_donotcontact'), 'dnc')
            ->innerJoin('dnc', $this->table('leads'), 'l', 'l.id = dnc.lead_id');

        if (null !== $ownerId) {
            $qb->andWhere('l.owner_id = :ownerId')->setParameter('ownerId', $ownerId);
        }

        if (null !== ($filters['reason'] ?? null)) {
            $qb->andWhere('dnc.reason = :reason')->setParameter('reason', $filters['reason']);
        }

        if (null !== ($filters['channel'] ?? null)) {
            $qb->andWhere('dnc.channel = :channel')->setParameter('channel', $filters['channel']);
        }

        if ('' !== ($filters['q'] ?? '')) {
            $like = '%'.$this->escapeLike($filters['q']).'%';
            $qb->andWhere(
                $qb->expr()->or(
                    'l.email LIKE :q',
                    'l.firstname LIKE :q',
                    'l.lastname LIKE :q',
                    "CONCAT_WS(' ', l.firstname, l.lastname) LIKE :q"
                )
            )->setParameter('q', $like);
        }

        $domain = $filters['domain'] ?? '';
        if ($withDomain && '' !== $domain) {
            if (str_starts_with($domain, '.')) {
                // „.gov.pl” = gov.pl i wszystkie jej poddomeny (np. domeny instytucjonalne)
                $qb->andWhere('('.self::DOMAIN_EXPR.' = :domainExact OR '.self::DOMAIN_EXPR.' LIKE :domainSuffix)')
                    ->setParameter('domainExact', substr($domain, 1))
                    ->setParameter('domainSuffix', '%'.$this->escapeLike($domain));
            } else {
                $qb->andWhere(self::DOMAIN_EXPR.' = :domain')->setParameter('domain', $domain);
            }
        }

        return $qb;
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }

    private function table(string $name): string
    {
        return (defined('MAUTIC_TABLE_PREFIX') ? MAUTIC_TABLE_PREFIX : '').$name;
    }
}
