<?php

namespace App\Util;

use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;

/** Minimal page-number pagination for admin lists. */
final class Pager
{
    public const PER_PAGE = 20;

    /** @param list<object> $items */
    private function __construct(public readonly array $items, public readonly int $page, public readonly int $pages, public readonly int $total)
    {
    }

    public static function paginate(QueryBuilder $qb, int $page): self
    {
        $page = max(1, $page);
        $qb->setFirstResult(($page - 1) * self::PER_PAGE)->setMaxResults(self::PER_PAGE);
        $paginator = new Paginator($qb);
        $total = count($paginator);

        return new self(iterator_to_array($paginator, false), $page, max(1, (int) ceil($total / self::PER_PAGE)), $total);
    }
}
