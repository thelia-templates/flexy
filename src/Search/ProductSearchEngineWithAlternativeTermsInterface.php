<?php

declare(strict_types=1);

namespace FlexyBundle\Search;

/**
 * An engine that looks for the term and its equivalents in the search dictionary of the core
 * (synonyms) in one query, and so ranks them together. Without it, productIds() is called once
 * for each of them.
 */
interface ProductSearchEngineWithAlternativeTermsInterface extends ProductSearchEngineInterface
{
    /**
     * Ids of the products matching the term or any of its alternative terms in the locale,
     * most relevant first, under the same rules as productIds().
     *
     * @param list<string> $alternativeTerms
     *
     * @return list<int>
     */
    public function productIdsMatchingAnyTerm(string $term, array $alternativeTerms, string $locale, int $limit): array;
}
