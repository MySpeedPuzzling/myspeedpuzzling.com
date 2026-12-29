<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\PuzzleSearchQuery;
use SpeedPuzzling\Web\Value\PuzzleSearchWord;
use SpeedPuzzling\Web\Value\SearchText;

/**
 * The one SQL fragment of the puzzle text search (docs/features/puzzle-names/README.md, "Search"): what a typed
 * search matches and how well, on the stored search keys `search_names` / `search_codes` - served by the trigram
 * indexes custom_puzzle_search_names_trgm and custom_puzzle_search_codes_trgm. Used by SearchPuzzle (count, page,
 * barcode lookup), GetMarketplaceListings and FindPuzzlesByExactEan, so every search agrees on what matches.
 *
 * A pattern the query has none of (PuzzleSearchQuery: null) leaves its test out of the SQL. DBAL binds only the
 * named parameters a statement holds, so `parameters()` serves every fragment.
 */
readonly final class PuzzleTextSearch
{
    /**
     * The lowest rank: the words of the text name the puzzle together, but no name of it holds any of them
     */
    private const int WORDS_RANK = -100;

    /**
     * The typed text is nothing but the puzzle's brand: after everything that holds it in a name, a code, an artist or a box
     */
    private const int BRAND_RANK = -1;

    /**
     * On brandsAsWords(): the brand's whole name is one the typed text may be (PuzzleSearchWord::wholeBrandNames())
     */
    private const string BRAND_NAMED = "replace(pts_brand.words, ' ', '') = ANY(:ptsBrandNames::text[])";

    public function __construct(
        private PuzzleSearchQuery $query,
    ) {
    }

    public static function fromUserInput(null|string $search): self
    {
        return new self(PuzzleSearchQuery::fromUserInput($search));
    }

    public function isEmpty(): bool
    {
        return $this->query->isEmpty();
    }

    /**
     * The match as a condition in parentheses - '' when nothing was typed (no text filter at all, browsing).
     *
     * A part of a code (5+ letters or digits) contains every whole code the query could be, so with one the
     * whole-code tests are left out: one index scan less, the same rows.
     *
     * A text of several words also finds the puzzles its words name together, one of them by more than a name - the
     * brand, the piece count or a code ("summer time 500", "trefl summer time", "summer time 37533"), wordsTest().
     * A single word that is the whole name of a brand ("trefl") finds the brand's puzzles, brandTest() - of several words
     * ("white mountain") wordsTest() finds them.
     */
    public function condition(string $alias): string
    {
        if ($this->query->isEmpty()) {
            return '';
        }

        $tests = ["{$alias}.search_names LIKE :ptsNamesContains"];

        foreach ($this->variantTests($alias) as [$key, $parameter]) {
            $tests[] = "{$key} LIKE :{$parameter}Contains";
        }

        if ($this->query->codePart !== null) {
            $tests[] = "({$alias}.search_codes LIKE :ptsCodePart AND " . self::codesPublic($alias) . ')';
        } else {
            $tests = [...$tests, ...$this->wholeCodeTests($alias)];
        }

        if ($this->query->artistContains !== null) {
            $tests[] = self::artistTest($alias);
            $tests[] = $this->boxTest($alias);
        }

        if ($this->query->words !== null) {
            $tests[] = $this->wordsTest($alias, $this->query->words->words);
        } elseif ($this->query->brandNames !== []) {
            $tests[] = self::brandTest($alias);
        }

        return '(' . implode(' OR ', $tests) . ')';
    }

    /**
     * How well a row matches, for `ORDER BY … DESC`: 6 the exact barcode or brand code, 5 a whole name, 4 a name holds
     * it as a whole word (anywhere: "Puzzle Moment: Parrot" for "parrot"), 3 a name or a word of it only starts with it
     * ("Parrots"), 2 a name contains it, 1 a part of a code (5+ letters or digits), 0 only an artist's or a box's name contains it
     * (the lowest tier - no test of its own here, the condition() found the row) or nothing was typed. Within a
     * rank the queries order by the most solved, so a popular whole-word match is not buried under barely solved
     * names that merely begin with the word.
     *
     * The whole-word regex runs only on the rows a name or word start already matched (the LIKE first) - the index
     * still serves only the condition, the score costs 1-3 ms more on a one- or two-letter search over the whole catalogue.
     *
     * **A typed apostrophe** ("Cat's") is something the fold drops - "Cat's" and "Cats" are one name for what matches.
     * For the order it counts: a name holding the query with its apostrophe (`search_names_apostrophes`, null for
     * the names without one) comes before every other match, with the same tiers on top (11 whole name, 10 whole word,
     * 9 starts with it, 8 contains it) - so "Cat's Got Mail" leads over the many puzzles named just "Cats". Without an
     * apostrophe typed nothing changes ("Cats" stays first for "cats").
     *
     * **Punctuation need not be typed as the name writes it**: "spiderman", "spider man" and "Spider–Man" find
     * "Spider-Man", "mr bean" finds "Mr. Bean: Holiday", "mr. bean" finds "Mr Bean" - the typed text is also tried
     * against the punctuation key (`search_names_loose`, every name without its punctuation, spaced and dropped) and,
     * without its own punctuation, against the names key (PuzzleSearchQuery::$looseVariants / $nameVariants, from 3
     * characters). Those matches rank 5 / 3 / 2 like whole / starting / containing names, but only after every tier
     * above - a row matching the typed text as it is keeps the rank it had.
     *
     * **Word by word** ("summer time 500"): what only the words found together (wordsTest()) comes after everything
     * above, below zero. The longer the run of typed words a name holds in one piece the better, and for one length a
     * whole name, then whole words, then a part: "Summer Time" before "Summer Times: The Stone Bridge" before "Time
     * for Summer".
     *
     * **A brand alone** ("trefl"): the brand's puzzles come last, below zero, so the names lead for a brand that is an
     * ordinary word ("king", "disney"). And the brand's name is no code of its puzzles: people write "RAVENSBURGER" into
     * the brand code field, which put exactly those few before everything.
     */
    public function score(string $alias): string
    {
        if ($this->query->isEmpty()) {
            return '0';
        }

        $tiers = [];
        $wholeCode = $this->wholeCodeTests($alias);
        // Behind an AND it is asked only of the few rows whose code matched, their brand read by its primary key
        $isNoBrand = $this->query->brandNames !== [] ? ' AND NOT ' . self::isNamedLikeItsBrand($alias) : '';

        if ($this->query->apostrophe !== null) {
            $key = "{$alias}.search_names_apostrophes";
            $tiers[] = "WHEN {$key} LIKE :ptsApostropheWhole THEN 11";
            $tiers[] = "WHEN {$key} LIKE :ptsApostropheStart OR {$key} LIKE :ptsApostropheWordStart"
                . " THEN CASE WHEN {$key} ~ :ptsApostropheWholeWord THEN 10 ELSE 9 END";
            $tiers[] = "WHEN {$key} LIKE :ptsApostropheContains THEN 8";
        }

        if ($wholeCode !== []) {
            $tiers[] = 'WHEN (' . implode(' OR ', $wholeCode) . "){$isNoBrand} THEN 6";
        }

        $tiers[] = "WHEN {$alias}.search_names LIKE :ptsNamesWhole THEN 5";
        $tiers[] = "WHEN {$alias}.search_names LIKE :ptsNamesStart OR {$alias}.search_names LIKE :ptsNamesWordStart"
            . " THEN CASE WHEN {$alias}.search_names ~ :ptsNamesWholeWord THEN 4 ELSE 3 END";
        $tiers[] = "WHEN {$alias}.search_names LIKE :ptsNamesContains THEN 2";

        // The punctuation tiers - after every tier above, so what matched before keeps its rank
        $variantTests = $this->variantTests($alias);

        if ($variantTests !== []) {
            $tiers[] = 'WHEN ' . self::anyOf($variantTests, ['Whole']) . ' THEN 5';
            $tiers[] = 'WHEN ' . self::anyOf($variantTests, ['Start', 'WordStart']) . ' THEN 3';
            $tiers[] = 'WHEN ' . self::anyOf($variantTests, ['Contains']) . ' THEN 2';
        }

        if ($this->query->codePart !== null) {
            $tiers[] = "WHEN {$alias}.search_codes LIKE :ptsCodePart AND " . self::codesPublic($alias) . "{$isNoBrand} THEN 1";
        }

        $hasLowerRank = $this->query->words !== null || $this->query->brandNames !== [];

        if ($hasLowerRank && $this->query->artistContains !== null) {
            $tiers[] = 'WHEN ' . self::artistTest($alias) . ' OR ' . $this->boxTest($alias) . ' THEN 0';
        }

        if ($this->query->words === null) {
            // What no test above names was found by its brand - asked so, the brands are not read once more
            return 'CASE ' . implode(' ', $tiers) . ' ELSE ' . ($hasLowerRank ? self::BRAND_RANK : 0) . ' END';
        }

        $names = "({$alias}.search_names || COALESCE({$alias}.search_names_loose, ''))";

        foreach ($this->query->words->stretches as $index => $stretch) {
            $rank = self::WORDS_RANK + 3 * $stretch->words;
            $tiers[] = "WHEN {$names} ~ :ptsStretch{$index}Contains THEN CASE"
                . " WHEN {$names} ~ :ptsStretch{$index}WholeName THEN " . ($rank + 2)
                . " WHEN {$names} ~ :ptsStretch{$index}WholeWords THEN " . ($rank + 1)
                . " ELSE {$rank} END";
        }

        return 'CASE ' . implode(' ', $tiers) . ' ELSE ' . self::WORDS_RANK . ' END';
    }

    /**
     * The barcode lookup: the typed number is one of the puzzle's EANs, leading zeros tolerated - never a part of a
     * longer code. Null when the input is no barcode number (nothing can match).
     *
     * The index is asked for a line ending with the number (no tag, no newline before it: their trigrams are in
     * nearly every key and only cost index pages), the whole `e:` line is checked on the few rows it finds.
     */
    public function barcodeCondition(string $alias): null|string
    {
        if ($this->query->eanLine === null) {
            return null;
        }

        return "({$alias}.search_codes LIKE :ptsEanLineEnd AND strpos({$alias}.search_codes, :ptsEanLine) > 0)";
    }

    /**
     * **Batch lookups** - many texts against the keys in one statement (the data import's pairing,
     * docs/features/data-import/pairing.md). Not through the trigram indexes: on production a whole-name `LIKE`
     * costs ~8.5 ms and a barcode `LIKE` ~3.7 ms each, so thousands of them are a minute. Instead the catalogue's keys
     * are split into their lines once (sqlNameLines() / sqlCodeLines() - a sequential scan of `puzzle`, ~10 ms) and
     * joined by **equality** with texts written exactly as the lines are (nameLine() / barcodeLine() /
     * brandCodeLine()): 5,000 puzzles in ~150 ms. The line format lives here and in PuzzleSearchKeys only -
     * PuzzleTextSearchLinesTest pins that the two agree. Whether a puzzle may be shown at all (hidden, secret) is the
     * caller's condition.
     *
     * One row per name of every puzzle: `id`, `pieces_count`, `line` (the folded name).
     */
    public static function sqlNameLines(): string
    {
        return "SELECT pts_puzzle.id, pts_puzzle.pieces_count, pts_line AS line"
            . " FROM puzzle pts_puzzle"
            . " CROSS JOIN LATERAL unnest(string_to_array(btrim(pts_puzzle.search_names, E'\\n'), E'\\n')) AS pts_line"
            . " WHERE pts_line <> ''";
    }

    /**
     * One row per code of every puzzle: `id`, `tag` (`e` a barcode number without leading zeros, `c` a brand code as
     * letters and digits - the check-digit aliases among them), `code` (the line without its tag).
     */
    public static function sqlCodeLines(): string
    {
        return "SELECT pts_puzzle.id, substring(pts_line from 1 for 1) AS tag, substring(pts_line from 3) AS code"
            . " FROM puzzle pts_puzzle"
            . " CROSS JOIN LATERAL unnest(string_to_array(btrim(pts_puzzle.search_codes, E'\\n'), E'\\n')) AS pts_line"
            . " WHERE pts_line LIKE 'e:%' OR pts_line LIKE 'c:%'";
    }

    /**
     * A name as a line of the names key holds it - '' when nothing is left.
     */
    public static function nameLine(string $name): string
    {
        return SearchText::fold($name);
    }

    /**
     * A barcode as an `e:` line holds it: its digits without leading zeros. Null when the text is no number (digits
     * with spaces, dashes or dots at most) - exactly what the typed search takes for a barcode.
     */
    public static function barcodeLine(string $number): null|string
    {
        $line = PuzzleSearchQuery::fromUserInput($number)->eanLine;

        return $line === null ? null : substr($line, 3, -1);
    }

    /**
     * A brand code as a `c:` line holds it: letters and digits only. Null without any.
     */
    public static function brandCodeLine(string $code): null|string
    {
        $line = SearchText::code($code);

        return $line === '' ? null : $line;
    }

    /**
     * A text as the similar-name lookup compares it: the search's fold. '' when nothing is left.
     */
    public static function foldedName(string $name): string
    {
        return SearchText::fold($name);
    }

    /**
     * The index part of "a name of the puzzle is similar to this text": the folded text is similar to some stretch
     * of the names key (pg_trgm's word similarity, served by custom_puzzle_search_names_trgm). The stretch need not
     * be one name - nameSimilarity() is the measure, this only narrows the rows. The threshold is the session's
     * `pg_trgm.word_similarity_threshold`: set it with similarNameThresholdStatement() in the same transaction.
     *
     * `$foldedExpression` is an SQL expression holding a foldedName().
     */
    public static function batchSimilarNameCondition(string $alias, string $foldedExpression): string
    {
        return "{$foldedExpression} <% {$alias}.search_names";
    }

    /**
     * How similar the puzzle's most similar name is to the text (0 - 1, pg_trgm's similarity of two whole texts):
     * every line of the names key is compared on its own, so a puzzle's other names neither help nor dilute.
     */
    public static function nameSimilarity(string $alias, string $foldedExpression): string
    {
        return "(SELECT MAX(similarity(pts_name_line, {$foldedExpression}))"
            . " FROM unnest(string_to_array(btrim({$alias}.search_names, E'\\n'), E'\\n')) AS pts_name_line)";
    }

    /**
     * Sets the threshold batchSimilarNameCondition() reads, for the running transaction only. Lower than the
     * similarity asked of a name: the stretch the index finds is measured a little differently than a whole name.
     */
    public static function similarNameThresholdStatement(float $similarity): string
    {
        return sprintf("SELECT set_config('pg_trgm.word_similarity_threshold', '%.2F', true)", max(0.1, $similarity - 0.1));
    }

    /**
     * @return array<string, string|int>
     */
    public function parameters(null|DateTimeImmutable $now = null): array
    {
        // The code tests compare with :ptsNow - pass the clock's now whenever condition() or score() is used
        $codesNow = $now !== null && $this->query->isEmpty() === false
            ? $now->format('Y-m-d H:i:s')
            : null;

        $variants = [];

        foreach (['ptsLoose' => $this->query->looseVariants, 'ptsNameVariant' => $this->query->nameVariants] as $prefix => $patterns) {
            foreach ($patterns as $index => $pattern) {
                $variants[$prefix . $index . 'Contains'] = $pattern->contains;
                $variants[$prefix . $index . 'Whole'] = $pattern->whole;
                $variants[$prefix . $index . 'Start'] = $pattern->start;
                $variants[$prefix . $index . 'WordStart'] = $pattern->wordStart;
            }
        }

        foreach ($this->query->boxContains() as $index => $pattern) {
            $variants['ptsBoxName' . $index] = $pattern;
        }

        return [...$variants, ...$this->wordParameters(), ...array_filter([
            'ptsNow' => $codesNow,
            'ptsNamesContains' => $this->query->namesContains,
            'ptsNamesWhole' => $this->query->namesWhole,
            'ptsNamesStart' => $this->query->namesStart,
            'ptsNamesWordStart' => $this->query->namesWordStart,
            'ptsNamesWholeWord' => $this->query->namesWholeWord,
            'ptsEanExact' => $this->query->eanExact,
            'ptsCodeExact' => $this->query->codeExact,
            'ptsCodePart' => $this->query->codePart,
            'ptsEanLine' => $this->query->eanLine,
            'ptsEanLineEnd' => $this->query->eanLineEnd,
            'ptsArtistContains' => $this->query->artistContains,
            'ptsBrandNames' => $this->query->brandNames !== [] ? '{"' . implode('","', $this->query->brandNames) . '"}' : null,
            'ptsBrandLetters' => $this->query->brandLetters,
            'ptsApostropheContains' => $this->query->apostrophe?->contains,
            'ptsApostropheWhole' => $this->query->apostrophe?->whole,
            'ptsApostropheStart' => $this->query->apostrophe?->start,
            'ptsApostropheWordStart' => $this->query->apostrophe?->wordStart,
            'ptsApostropheWholeWord' => $this->query->apostrophe?->wholeWord,
        ], static fn (null|string $pattern): bool => $pattern !== null)];
    }

    /**
     * Every word is in a name, the brand, the piece count, a code or an artist of the puzzle - and at least one of them
     * is the brand, the piece count or a code. Words that are only in its names in another order are no match:
     * "rome (italy)" is no search for "Romeo (Italy)". PuzzleSearchFallback tries them when nothing was found at all.
     *
     * The second half asks the brand of the few puzzles left by its primary key, not all the brands once more.
     *
     * @param list<PuzzleSearchWord> $words
     */
    private function wordsTest(string $alias, array $words): string
    {
        $everyWord = [];
        $facts = [];
        $brands = [];

        foreach ($words as $index => $word) {
            $factsOfWord = [];

            if ($word->pieces !== null) {
                $factsOfWord[] = "{$alias}.pieces_count = :ptsWord{$index}Pieces::int";
            }

            foreach (['CodePart' => $word->codePart, 'EanExact' => $word->eanExact, 'CodeExact' => $word->codeExact] as $name => $pattern) {
                if ($pattern !== null) {
                    $factsOfWord[] = "({$alias}.search_codes LIKE :ptsWord{$index}{$name} AND " . self::codesPublic($alias) . ')';
                }
            }

            $tests = $factsOfWord;

            foreach (array_keys($word->names) as $variant) {
                $tests[] = "{$alias}.search_names LIKE :ptsWord{$index}Name{$variant}";
                $tests[] = "{$alias}.search_names_loose LIKE :ptsWord{$index}Name{$variant}";
            }

            $brandTests = [];

            if ($word->brandWord !== null) {
                $brandTests[] = "pts_brand.words LIKE :ptsWord{$index}Brand";
            }

            if ($word->brandStart !== null) {
                $brandTests[] = "replace(pts_brand.words, ' ', '') LIKE :ptsWord{$index}BrandStart";
            }

            if ($brandTests !== []) {
                $tests[] = "{$alias}.manufacturer_id = ANY(ARRAY(SELECT pts_brand.id FROM (" . self::brandsAsWords(self::mayHoldLetters("ptsWord{$index}BrandLetters")) . ') pts_brand'
                    . ' WHERE ' . implode(' OR ', $brandTests) . '))';
            }

            if ($word->artist !== null) {
                $tests[] = self::artistTest($alias, "ptsWord{$index}Artist");
            }

            $everyWord[] = '(' . implode(' OR ', $tests) . ')';
            $facts = [...$facts, ...$factsOfWord];
            $brands = $word->namesABrand() ? [...$brands, ...$brandTests] : $brands;
        }

        // Nothing but short or generic words ("of the") and no number: a search for a name
        if ($brands === [] && $facts === []) {
            $facts[] = 'FALSE';
        }

        if ($brands !== []) {
            $facts[] = 'EXISTS (SELECT 1 FROM (' . self::brandsAsWords("WHERE pts_manufacturer.id = {$alias}.manufacturer_id") . ') pts_brand'
                . ' WHERE (' . implode(' OR ', $brands) . '))';
        }

        return '(' . implode(' AND ', $everyWord) . ' AND (' . implode(' OR ', $facts) . '))';
    }

    /**
     * The brands with their names as `words` of letters and digits, a space around each: " d toys ", " mcdonalds ". A
     * brand has no stored search key, so Postgres folds it here, close to SearchText::fold(): accents, case, apostrophes
     * dropped. OFFSET 0 keeps the fold computed once per brand. The fold is slow (~4 µs a name, 10 ms for all of them on
     * production) - a statement looking for a brand asks mayHoldLetters() first.
     */
    private static function brandsAsWords(string $where = ''): string
    {
        return "SELECT pts_manufacturer.id, ' ' || regexp_replace("
            . "translate(lower(immutable_unaccent(pts_manufacturer.name)), '''`´’‘', ''), '[^[:alnum:]]+', ' ', 'g') || ' ' AS words"
            . " FROM manufacturer pts_manufacturer {$where} OFFSET 0";
    }

    /**
     * The brands worth folding: the letters of the text stand in the name in their order. Folding a name of plain ASCII
     * only lowers its case and drops or spaces its punctuation, so no brand is lost; any other name (a few of a hundred) is
     * always folded. 10 → 1.4 ms on production (2,646 brands).
     */
    private static function mayHoldLetters(string $parameter): string
    {
        return 'WHERE octet_length(pts_manufacturer.name) <> length(pts_manufacturer.name)'
            . " OR lower(pts_manufacturer.name) LIKE :{$parameter}";
    }

    /**
     * The whole typed text is the name of the puzzle's brand ("trefl", "cobblehill", "buffalo" for Buffalo Games) - never
     * only the start of it: "rave" is no search for all of Ravensburger. Of several brands named so ("Arrow Puzzles" and
     * "Arrow Games", an unapproved double) the one with the most puzzles.
     *
     * One brand and not a list of them on purpose: of a list the planner expects ten brands' puzzles for every text, brand
     * or not, and then reads the whole puzzle_statistics for a search that finds three.
     */
    private static function brandTest(string $alias): string
    {
        return "({$alias}.manufacturer_id = (SELECT pts_brand.id FROM (" . self::brandsAsWords(self::mayHoldLetters('ptsBrandLetters')) . ') pts_brand'
            . ' WHERE ' . self::BRAND_NAMED
            . ' ORDER BY (SELECT count(*) FROM puzzle pts_of_brand WHERE pts_of_brand.manufacturer_id = pts_brand.id) DESC, pts_brand.id LIMIT 1))';
    }

    /**
     * The same question about one row at a time - for the few rows a code found
     */
    private static function isNamedLikeItsBrand(string $alias): string
    {
        return 'EXISTS (SELECT 1 FROM (' . self::brandsAsWords("WHERE pts_manufacturer.id = {$alias}.manufacturer_id") . ') pts_brand'
            . ' WHERE ' . self::BRAND_NAMED . ')';
    }

    /**
     * @return array<string, string|int>
     */
    private function wordParameters(): array
    {
        $parameters = [];

        foreach ($this->query->words->words ?? [] as $index => $word) {
            foreach ($word->names as $variant => $pattern) {
                $parameters["ptsWord{$index}Name{$variant}"] = $pattern;
            }

            $parameters = [...$parameters, ...array_filter([
                "ptsWord{$index}Brand" => $word->brandWord,
                "ptsWord{$index}BrandStart" => $word->brandStart,
                "ptsWord{$index}BrandLetters" => $word->brandLetters,
                "ptsWord{$index}Pieces" => $word->pieces,
                "ptsWord{$index}EanExact" => $word->eanExact,
                "ptsWord{$index}CodeExact" => $word->codeExact,
                "ptsWord{$index}CodePart" => $word->codePart,
                "ptsWord{$index}Artist" => $word->artist,
            ], static fn (null|int|string $value): bool => $value !== null)];
        }

        foreach ($this->query->words->stretches ?? [] as $index => $stretch) {
            $parameters["ptsStretch{$index}Contains"] = $stretch->contains;
            $parameters["ptsStretch{$index}WholeName"] = $stretch->wholeName;
            $parameters["ptsStretch{$index}WholeWords"] = $stretch->wholeWords;
        }

        return $parameters;
    }

    /**
     * The punctuation tests: [key column, parameter prefix] - parameters() binds `<prefix>Contains/Whole/Start/WordStart`.
     *
     * @return list<array{string, string}>
     */
    private function variantTests(string $alias): array
    {
        $tests = [];

        foreach (array_keys($this->query->looseVariants) as $index) {
            $tests[] = ["{$alias}.search_names_loose", 'ptsLoose' . $index];
        }

        foreach (array_keys($this->query->nameVariants) as $index) {
            $tests[] = ["{$alias}.search_names", 'ptsNameVariant' . $index];
        }

        return $tests;
    }

    /**
     * @param list<array{string, string}> $tests
     * @param list<string> $patterns
     */
    private static function anyOf(array $tests, array $patterns): string
    {
        $likes = [];

        foreach ($tests as [$key, $parameter]) {
            foreach ($patterns as $pattern) {
                $likes[] = "{$key} LIKE :{$parameter}{$pattern}";
            }
        }

        return '(' . implode(' OR ', $likes) . ')';
    }

    /**
     * @return list<string>
     */
    private function wholeCodeTests(string $alias): array
    {
        $tests = [];

        if ($this->query->eanExact !== null) {
            $tests[] = "({$alias}.search_codes LIKE :ptsEanExact AND " . self::codesPublic($alias) . ')';
        }

        if ($this->query->codeExact !== null) {
            $tests[] = "({$alias}.search_codes LIKE :ptsCodeExact AND " . self::codesPublic($alias) . ')';
        }

        return $tests;
    }

    /**
     * An artist of the puzzle has a name - main or other (docs/features/artists/other-names.md) - containing the query (docs/features/artists/README.md "Search", 3+ characters).
     * The artists' puzzles are read once (an InitPlan) and looked up by the primary key, so the trigram bitmaps of the
     * names and codes stay one BitmapOr - `IN (SELECT …)` in an OR made the planner scan every puzzle (local copy,
     * 41k puzzles, 12k artist links: 0.3 → 9 ms for "parrot", the array form 0.4 ms). A secret puzzle is never found
     * through its artist, like by its codes - its artists are masked wherever its codes are.
     */
    private static function artistTest(string $alias, string $parameter = 'ptsArtistContains'): string
    {
        return "({$alias}.id = ANY(ARRAY(SELECT pts_pa.puzzle_id FROM puzzle_artist pts_pa"
            . ' INNER JOIN artist pts_artist ON pts_artist.id = pts_pa.artist_id'
            . ' WHERE (pts_artist.name_key LIKE :' . $parameter . ' OR pts_artist.other_name_keys LIKE :' . $parameter . ')))'
            . ' AND ' . self::codesPublic($alias) . ')';
    }

    /**
     * The puzzle comes in a box one of whose names contains the query (docs/features/multi-box/README.md) - "Happy Days No6" finds
     * its four puzzles, whatever they are named. The same shape and tier as artistTest(). Said only of what the box page
     * shows: approved puzzles without a secret, and at least two of them.
     */
    private function boxTest(string $alias): string
    {
        $names = implode(' OR ', array_map(static fn (int $index): string => 'pts_box.name_key LIKE :ptsBoxName' . $index, array_keys($this->query->boxContains())));

        return "({$alias}.id = ANY(ARRAY(SELECT pts_item.puzzle_id FROM puzzle_box pts_box"
            . ' INNER JOIN puzzle_box_item pts_item ON pts_item.puzzle_box_id = pts_box.id'
            . " WHERE ({$names})"
            . ' AND (SELECT count(*) FROM puzzle_box_item pts_other INNER JOIN puzzle pts_other_puzzle ON pts_other_puzzle.id = pts_other.puzzle_id'
            . ' WHERE pts_other.puzzle_box_id = pts_box.id AND pts_other_puzzle.approved = true AND ' . self::codesPublic('pts_other_puzzle') . ') > 1))'
            . " AND {$alias}.approved = true AND " . self::codesPublic($alias) . ')';
    }

    /**
     * A puzzle whose picture a competition keeps secret is never found by its codes - an EAN or brand code gives the
     * box away (PuzzleSecrecy). :ptsNow is the clock's now, bound by parameters($now) like every other surface.
     */
    private static function codesPublic(string $alias): string
    {
        $now = ':ptsNow::timestamp';

        return "(({$alias}.hide_image_until IS NULL OR {$alias}.hide_image_until <= {$now})"
            . " AND ({$alias}.hide_until IS NULL OR {$alias}.hide_until <= {$now}))";
    }
}
