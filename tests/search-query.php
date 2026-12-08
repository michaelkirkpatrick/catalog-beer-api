<?php
/*--
Offline regression test for SearchQuery — how a search string becomes the
FULLTEXT and name conditions of Brewer::search() and Beer::search().

Run it with:  php tests/search-query.php

No database and no network. The short-word cases come from the 2026-12-08
miss: "E9 Brewing" did not find "E9 Brewing Co.", because "E9" is under
innodb_ft_min_token_size (3), is never indexed, and a required "+E9*" failed
the whole boolean AND. The SQL these fragments build was checked against
production's data the same day; this test pins the fragments themselves.
--*/

require_once __DIR__ . '/../public_html/classes/SearchQuery.class.php';

$pass = 0;
$fail = 0;

function check($label, $actual, $expected){
    global $pass, $fail;
    if($actual === $expected){
        $pass++;
        printf("  ok    %s\n", $label);
    }else{
        $fail++;
        printf("  FAIL  %s\n        expected: %s\n        actual:   %s\n",
            $label, var_export($expected, true), var_export($actual, true));
    }
}

echo "terms(): long words go to the boolean query, short ones aside\n";
$t = SearchQuery::terms('E9 Brewing');
check('E9 Brewing: bool has no +E9*', $t['bool'], '+Brewing*');
check('E9 Brewing: E9 is short', $t['short'], ['E9']);
check('E9 Brewing: nl keeps everything', $t['nl'], 'E9 Brewing');

$t = SearchQuery::terms('Fanatic Brewing Co.');
check('"Co" no longer required in FULLTEXT', $t['bool'], '+Fanatic* +Brewing*');
check('"Co" is short', $t['short'], ['Co']);

$t = SearchQuery::terms('E9');
check('short only: empty bool', $t['bool'], '');
check('short only: the term', $t['short'], ['E9']);

$t = SearchQuery::terms('3 Floyds');
check('single digit is short', $t['short'], ['3']);
check('single digit: bool', $t['bool'], '+Floyds*');

$t = SearchQuery::terms('Sierra Nevada');
check('all long: unchanged bool', $t['bool'], '+Sierra* +Nevada*');
check('all long: no short', $t['short'], []);

$t = SearchQuery::terms('Pliny the Elder');
check('stopword dropped, not short', $t['short'], []);
check('stopword dropped from bool', $t['bool'], '+Pliny* +Elder*');

$t = SearchQuery::terms('De Dochter van de Korenaar');
check('short stopword ("de") is not a short term', $t['short'], []);

$t = SearchQuery::terms('Öl Bryggeri');
check('characters, not bytes: "Öl" (3 bytes) is short', $t['short'], ['Öl']);
$t = SearchQuery::terms('Bär');
check('"Bär" (4 bytes, 3 chars) is long', $t['bool'], '+Bär*');

echo "\nwordPrefixPattern()\n";
check('pattern', SearchQuery::wordPrefixPattern('E9'), '(^|[^\p{L}\p{N}])E9');

echo "\nnameTier()\n";
$tier = SearchQuery::nameTier(SearchQuery::terms('E9 Brewing'), 'name');
check('mixed: MATCH and LIKE/REGEXP',
    $tier['sql'], '(MATCH(name) AGAINST(? IN BOOLEAN MODE) > 0 AND name LIKE ? AND name REGEXP ?)');
check('mixed: params in order',
    $tier['params'], ['+Brewing*', '%E9%', '(^|[^\p{L}\p{N}])E9']);

$tier = SearchQuery::nameTier(SearchQuery::terms('Sierra Nevada'), 'b.name');
check('long only: the old condition', $tier['sql'], '(MATCH(b.name) AGAINST(? IN BOOLEAN MODE) > 0)');
check('long only: one param', $tier['params'], ['+Sierra* +Nevada*']);

$tier = SearchQuery::nameTier(SearchQuery::terms('90'), 'b.name');
check('short only', $tier['sql'], '(b.name LIKE ? AND b.name REGEXP ?)');

$tier = SearchQuery::nameTier(SearchQuery::terms('the'), 'name');
check('nothing usable: FALSE', $tier['sql'], 'FALSE');
check('nothing usable: no params', $tier['params'], []);

echo "\nshortOnlyWhere()\n";
$w = SearchQuery::shortOnlyWhere(SearchQuery::terms('E9'), 'name');
check('short only: adds a name scan', $w['sql'], ' OR (name LIKE ? AND name REGEXP ?)');
check('short only: params', $w['params'], ['%E9%', '(^|[^\p{L}\p{N}])E9']);

$w = SearchQuery::shortOnlyWhere(SearchQuery::terms('E9 Brewing'), 'name');
check('with a long term: nothing (MATCH drives the WHERE)', $w['sql'], '');

$w = SearchQuery::shortOnlyWhere(SearchQuery::terms('the'), 'name');
check('nothing usable: nothing', $w['sql'], '');

echo "\nPlaceholders match parameters\n";
foreach(['E9 Brewing', 'E9', '3 Floyds', 'Sierra Nevada', 'the', 'a b c d'] as $q){
    $t = SearchQuery::terms($q);
    foreach([SearchQuery::nameTier($t, 'name'), SearchQuery::shortOnlyWhere($t, 'name')] as $frag){
        check("\"$q\": " . substr_count($frag['sql'], '?') . ' placeholders',
            substr_count($frag['sql'], '?'), count($frag['params']));
    }
}

printf("\n%d passed, %d failed\n\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
