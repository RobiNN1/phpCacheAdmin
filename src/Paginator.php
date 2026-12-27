<?php
/**
 * This file is part of the phpCacheAdmin.
 * Copyright (c) Róbert Kelčák (https://kelcak.com/)
 */

declare(strict_types=1);

namespace RobiNN\Pca;

readonly class Paginator {
    private int $total;

    /**
     * @var array<int|string, mixed>
     */
    private array $paginated;

    private int $page;

    private int $per_page;

    /**
     * @param array<int|string, mixed>              $items All items, or only the current page with $total.
     * @param array<int, array<int|string, string>> $url
     * @param int|null                              $total Count of all items.
     */
    public function __construct(
        array         $items,
        private array $url = [['pp', 's', 'view'], ['p' => '']],
        ?int          $total = null
    ) {
        ['page' => $this->page, 'per_page' => $this->per_page] = self::current();
        $this->total = $total ?? count($items);
        $this->paginated = $total !== null ? $items : array_slice($items, $this->offset(), $this->per_page, true);
    }

    /**
     * The page from the URL.
     *
     * @return array{page: int, per_page: int, offset: int}
     */
    public static function current(): array {
        $per_page = min(1000, max(1, Http::get('pp', 50))); // this is intentionally limited to 1000
        $page = min(intdiv(PHP_INT_MAX, $per_page * 2), max(1, Http::get('p', 1))); // the offset must stay an integer

        return ['page' => $page, 'per_page' => $per_page, 'offset' => $per_page * ($page - 1)];
    }

    private function offset(): int {
        return $this->per_page * ($this->page - 1);
    }

    /**
     * @return array<int|string, mixed>
     */
    public function getPaginated(): array {
        return $this->paginated;
    }

    /**
     * @return array<int, int|string>
     */
    public function getPages(): array {
        $pages = [];

        $total_pages = (int) ceil($this->total / $this->per_page);
        $show_pages = 3; // number of pages displayed before and after the current page

        if ($total_pages > 1 && $this->page <= $total_pages) {
            if ($total_pages > ($show_pages * 2) + 2) {
                $pages[] = 1; // always show the first page

                $i = max(2, $this->page - $show_pages);

                if ($i > 2) {
                    $pages[] = '..';
                }

                $min = min($this->page + $show_pages, $total_pages - 1);

                for (; $i <= $min; $i++) {
                    $pages[] = $i;
                }

                if ($i < $total_pages) {
                    $pages[] = '..';
                }

                $pages[] = $total_pages; // always show the last page
            } else {
                for ($i = 1; $i <= $total_pages; $i++) {
                    $pages[] = $i;
                }
            }
        }

        return $pages;
    }

    public function render(): string {
        $count = count($this->paginated);

        /** @var array<int, int> $select */
        $select = [50, 100, 200, 300, 400, 500, 1000];

        if (!in_array($this->per_page, $select, true)) {
            $select[] = $this->per_page;
            sort($select);
        }

        return Template::get()->render('components/paginator', [
            'first_on_page' => Format::number($count > 0 ? $this->offset() + 1 : 0),
            'last_on_page'  => Format::number($count > 0 ? $this->offset() + $count : 0),
            'total'         => Format::number($this->total),
            'current_page'  => $this->page,
            'per_page'      => $this->per_page,
            'select'        => array_combine($select, $select),
            'url'           => Http::queryString($this->url[0], $this->url[1]),
            'pages'         => $this->getPages(),
        ]);
    }
}
