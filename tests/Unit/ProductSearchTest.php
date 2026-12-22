<?php
namespace Tests\Unit;
use App\Support\ProductSearch;
use PHPUnit\Framework\TestCase;

class ProductSearchTest extends TestCase
{
    private function product($name, $sku, $variants = [])
    {
        return (object) ['name' => $name, 'sku' => $sku, 'barcode' => null, 'variants' => $variants];
    }

    /** Real record: colour/size live in the name, SKU is unrelated. */
    private function alBaseetWhite()
    {
        return $this->product('Al Baseet Arabian Jubba White - 50 / 21', 'VAR-761');
    }

    public function test_colour_initial_shorthand_matches_name_not_sku(): void
    {
        $this->assertGreaterThan(0, ProductSearch::score($this->alBaseetWhite(), 'w50/21'));
        $this->assertGreaterThan(0, ProductSearch::score($this->alBaseetWhite(), 'W50/21'));
    }

    public function test_shorthand_ranks_exact_colour_size_first(): void
    {
        $white = $this->alBaseetWhite();
        $black = $this->product('Al Baseet Arabian Jubba Black - 50 / 21', 'VAR-762');
        $whiteWrongSize = $this->product('Al Baseet Arabian Jubba White - 52 / 22', 'VAR-763');
        $wear = $this->product('Safa Wear Arabian Jubba Ash - 50 / 21', 'VAR-764');

        // w = white: black/ash same-size and white wrong-size excluded.
        $this->assertSame(0, ProductSearch::score($black, 'w50/21'));
        $this->assertSame(0, ProductSearch::score($whiteWrongSize, 'w50/21'));
        $this->assertSame(0, ProductSearch::score($wear, 'w50/21'));

        // b = black.
        $this->assertGreaterThan(0, ProductSearch::score($black, 'b50/21'));
        $this->assertSame(0, ProductSearch::score($white, 'b50/21'));

        // Among white 50/21 families the exact match scores equally and
        // alphabetical tie-break puts Al Baseet first. Mirror the ranking
        // sort used in ProductController: sortBy() with an array takes
        // comparators, so a key-extractor closure returning -score is not
        // a valid first comparator (it never returns 0, so the tie-break
        // is never reached and input order wins).
        $otherWhite = $this->product('Rayaan Classic Jubba White - 50 / 21', 'VAR-765');
        $ranked = collect([$otherWhite, $white])
            ->map(fn ($p) => ['p' => $p, 'score' => ProductSearch::score($p, 'w50/21')])
            ->sortBy([['score', 'desc'], fn ($a, $b) => strcasecmp($a['p']->name, $b['p']->name)])
            ->map(fn ($x) => $x['p'])->values();
        $this->assertSame('VAR-761', $ranked[0]->sku);
    }

    public function test_loose_substring_matches_are_rejected(): void
    {
        // "21" inside a longer number, "w" inside Wear: no match.
        $p = $this->product('Safa Wear Arabian Jubba White - 52 / 121', 'VAR-2100');
        $this->assertSame(0, ProductSearch::score($p, 'w50/21'));
        $this->assertSame(0, ProductSearch::score($this->alBaseetWhite(), 'baseet 5'));
        $this->assertSame(0, ProductSearch::score($this->alBaseetWhite(), 'rayyan'));
    }

    public function test_exact_sku_still_ranks_highest(): void
    {
        $exact = $this->product('Some Product', 'w50/21');
        $this->assertSame(1000, ProductSearch::score($exact, 'w50/21'));
        $this->assertGreaterThan(
            ProductSearch::score($this->alBaseetWhite(), 'w50/21'),
            ProductSearch::score($exact, 'w50/21'));
        $this->assertGreaterThan(0, ProductSearch::score($this->alBaseetWhite(), 'VAR-761'));
    }

    public function test_name_tokens_still_match(): void
    {
        $this->assertGreaterThan(0, ProductSearch::score($this->alBaseetWhite(), 'baseet white 50'));
        $this->assertGreaterThan(0, ProductSearch::score($this->alBaseetWhite(), 'baseet 50/21'));
        $this->assertSame(0, ProductSearch::score($this->alBaseetWhite(), 'baseet black'));
    }

    public function test_terms_expand_colour_initial_for_candidate_fetch(): void
    {
        $terms = ProductSearch::terms('w50/21');
        $this->assertContains('white', $terms);
        $this->assertContains('50/21', $terms);
        $this->assertContains('50', $terms);
        $this->assertContains('21', $terms);
        $this->assertContains('black', ProductSearch::terms('b50/21'));
    }
}
