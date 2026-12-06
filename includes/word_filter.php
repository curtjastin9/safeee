<?php
declare(strict_types=1);

/**
 * Word filter — blocks English and Tagalog (Filipino/Bisaya) profanity, sexual slurs
 * and racist/discriminatory slurs, including disguised spellings:
 *   f*ck, f.u.c.k, f u c k, fuuuck, sh1t, @ss, p u t a n g i n a, accents, zero-width chars.
 *
 *   $bad = chat_find_bad_word($text);   // null = clean, string = the offending word
 *   wf_guard_request($userId);          // scans EVERY text field of a POST (used in dashboard.php)
 *
 * To add words, append to the lists below (lowercase, plain letters).
 * NOTE: words with double letters (coon, gook, boob...) go in wf_raw_words(),
 * because the normal lists collapse repeated letters ("coon" would become "con").
 */

/** Words that are blocked only when they appear as a whole word. */
function wf_exact_words(): array
{
    return [
        // English — profanity
        'fuck','fucks','fucked','fucker','fuckers','fucking','fck','fuk','fvck','phuck','wtf','stfu',
        'fuckwit','fuckface','fuckhead','fuckboy','fuckin','fuckup','motherfuckin','mfer',
        'shit','shits','shitty','shite','sht','bullshit','bullshitter','shithead','shitface','shitbag','dipshit','horseshit',
        'bitch','bitches','bitchy','biatch','btch','bitchass','sonofabitch',
        'asshole','assholes','arsehole','bastard','bastards','dick','dicks','dickhead','dickface','dickwad','cock','cocks','cocksucker','cockhead',
        'pussy','pussies','cunt','cunts','twat','twats','whore','whores','slut','sluts','slutty','skank','douche','douchebag','douchebags','wanker','wankers','wank',
        'prick','jerkoff','jackoff','blowjob','blowjobs','handjob','cumshot','cumshots','cum','cumming','jizz','dildo','porn','porno','pornhub','motherfucker','motherfuckers',
        'mofo','bellend','knobhead','tosser','thot','cuck','cuckold','anal','anus','orgasm',
        'piss','pissed','crap','damn','dammit','damnit','goddamn','goddamned','bollocks','tits',
        'titties','boobs','rape','raped','rapist','horny','masturbate','vagina','penis','semen',
        // English — racist / discriminatory slurs
        'nigga','niggas','nigger','niggers','negro','negroes','darkie','darky',
        'faggot','faggots','fag','fags','fagot','faggy','dyke','tranny','shemale',
        'retard','retarded','spastic','spaz','mongoloid',
        'spic','spics','chink','chinks','kike','kikes','wetback','wetbacks','beaner','beaners','paki','pakis','towelhead','raghead','zipperhead','slanteye','honky','jap','japs',
        'whoreson','sonofawhore',
        // English — sexual abuse
        'pedo','pedophile','paedo','paedophile','molester','incest',
        // Tagalog / Filipino / Bisaya
        'puta','putang','putangina','potangina','tangina','tanginamo','tanginang','kingina','kinangina','pota','potek',
        'putek','pucha','puchang','putcha','putragis','punyeta','punyemas','gago','gaga','gagong','gagu','tanga','bobo',
        'boba','ulol','ulul','tarantado','tarantada','siraulo','engot','shunga','ungas','gunggong','hinayupak','leche',
        'lintik','buwisit','bwisit','bwiset','buwiset','kupal','pokpok','puki','pukinangina','pekpek','tite','titi',
        'burat','bayag','kantot','kantutan','jakol','jakolero','salsal','hindot','hindutan','iyot','tamod','walanghiya',
        'walangyo','pakyu','pakshet','yawa','giatay','buang','bilat','bayot','bwakanang','bwakananginamo','pisti',
        'pesteng','lintikan','hampaslupa','ogag','gagi','ampota','amputa','ampotek','putanginamo','pakingshet','pakingyu',
    ];
}

/** Whole words matched exactly as typed (no repeated-letter collapsing). */
function wf_raw_words(): array
{
    return [
        'ass', 'asses', 'arse', 'arses', 'asshat', 'jackass', 'dumbass', 'smartass', 'badass', 'fatass', 'kickass',
        'asswipe', 'assclown', 'asshead', 'asslicker',
        // double-letter words (would be damaged by the collapsing used elsewhere)
        'coon', 'coons', 'gook', 'gooks', 'boob', 'boobs', 'poontang', 'jiz', 'hooker', 'hookers',
    ];
}

/** Stems blocked even when attached to other letters (fuckingly, putangina-mo, ...). */
function wf_stems(): array
{
    return [
        'fuck','shit','bitch','cunt','nigg','faggot','motherf','asshole','bullshit','dickhead','whore','bastard',
        'putang','tangina','kingina','kinangina','putragis','punyeta','pakyu','pakshet','pakingshet','pekpek','kantot',
        'tarantado','hinayupak','pukinang','potangina','amputa','bwakanang','walanghiya','buwisit','bwisit','siraulo',
        'wetback','towelhead','raghead','pedophil','paedophil','cocksuck','dipshit','jackoff','blowjob','handjob',
    ];
}

/** Stem matches that are legitimate words. */
function wf_allowed_words(): array
{
    return ['shiitake', 'shitake', 'shitzu', 'shihtzu', 'shitzus', 'bastardo', 'scunthorpe'];
}

/** Multi-word phrases, written without spaces, matched against adjacent words. */
function wf_phrases(): array
{
    return [
        'putangina','tangina','kingina','kinangina','potangina','pakyu','pakshet','pakingshet','pakingyu','putragis',
        'sonofabitch','sonofawhore','motherfucker','bwakananginamo','tanginamo','putanginamo','hayopka','animalka',
        'gagoka','tangaka','boboka','ulolka','tarantadoka','kupalka','sirauloka','pukingina','pukinangina','ampota',
        'fuckyou','fuckoff','shutthefuckup','suckmydick','jerkoff','blowjob','handjob','putangamo','gagongina',
        'yawaka','pakyo','puchang','pisti',
        'gofuckyourself','killyourself','kys','whitepower','blackscum',
    ];
}

/** Lower-case, strip accents, strip invisible characters. */
function wf_clean(string $s): string
{
    $s = str_replace(
        ["\u{200B}", "\u{200C}", "\u{200D}", "\u{2060}", "\u{FEFF}", "\u{00AD}"],
        '',
        $s
    );
    if (function_exists('transliterator_transliterate')) {
        $t = @transliterator_transliterate('NFD; [:Nonspacing Mark:] Remove; NFC; Any-Latin; Latin-ASCII', $s);
        if (is_string($t)) $s = $t;
    } elseif (function_exists('iconv')) {
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        if (is_string($t) && $t !== '') $s = $t;
    }
    return strtolower($s);
}

/** Map look-alike symbols/digits to letters. */
function wf_leet(string $s): string
{
    return strtr($s, [
        '@' => 'a', '4' => 'a', '^' => 'a',
        '8' => 'b',
        '(' => 'c',
        '3' => 'e',
        '6' => 'g', '9' => 'g',
        '!' => 'i', '1' => 'i', '|' => 'i',
        '0' => 'o',
        '$' => 's', '5' => 's',
        '7' => 't', '+' => 't',
        '*' => 'u', '#' => 'h',
    ]);
}

/** Letters only, with runs of the same letter collapsed ("fuuuck" -> "fuck"). */
function wf_norm(string $s): string
{
    $s = preg_replace('/[^a-z]/', '', $s) ?? '';
    return preg_replace('/(.)\1+/', '$1', $s) ?? '';
}

/**
 * Returns the blocked word that was found, or null when the text is clean.
 */
function chat_find_bad_word(string $text): ?string
{
    static $exact = null, $raw = null, $stems = null, $phrases = null, $allowed = null;
    if ($exact === null) {
        $exact   = array_flip(array_map('wf_norm', wf_exact_words()));
        $raw     = array_flip(wf_raw_words());
        $stems   = array_values(array_unique(array_map('wf_norm', wf_stems())));
        $phrases = array_flip(array_map('wf_norm', wf_phrases()));
        $allowed = array_flip(array_map('wf_norm', wf_allowed_words()));
    }

    $clean = wf_clean($text);
    if ($clean === '') return null;

    // Split into chunks on whitespace; each chunk keeps its inner punctuation
    // so "f.u.c.k" and "sh!t" survive as one unit.
    $chunks = preg_split('/\s+/u', $clean, -1, PREG_SPLIT_NO_EMPTY) ?: [];

    // Join runs of single-character chunks:  "f u c k" -> "fuck".
    $units = [];
    $run = '';
    foreach ($chunks as $c) {
        $bare = preg_replace('/[^a-z0-9@$!|+*#^()]/', '', $c) ?? '';
        if (strlen($bare) === 1 && strlen($c) <= 2) {
            $run .= $bare;
            continue;
        }
        if ($run !== '') { $units[] = $run; $run = ''; }
        $units[] = $c;
    }
    if ($run !== '') $units[] = $run;

    $words = [];   // normalised candidate words, in order
    foreach ($units as $u) {
        // Look-alike symbols/digits only count inside tokens that also contain a
        // real letter, so prices and phone numbers ("455", "$500") are never read as words.
        $leet = static fn(string $t): string => preg_match('/[a-z]/', $t) ? wf_leet($t) : $t;
        $variants = [wf_norm($leet($u))];
        // "hell.shit" / "you,fuck" -> also test each punctuation-separated piece
        foreach (preg_split('/[^a-z0-9@$!|+*#^()]+/', $u, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            $variants[] = wf_norm($leet($piece));
            $pr = preg_replace('/[^a-z]/', '', $leet($piece)) ?? '';
            if ($pr !== '' && isset($raw[$pr])) return $pr;
        }
        $variants[] = wf_norm($u);
        $rawv = preg_replace('/[^a-z]/', '', $leet($u)) ?? '';
        if ($rawv !== '' && (isset($raw[$rawv]) || preg_match('/^as{2,}$/', $rawv))) return $rawv === '' ? 'ass' : (preg_match('/^as{2,}$/', $rawv) ? 'ass' : $rawv);
        $variants = array_values(array_filter(array_unique($variants), static fn($v) => $v !== ''));
        $words[] = $variants;
    }

    foreach ($words as $variants) {
        foreach ($variants as $v) {
            if (isset($allowed[$v])) continue;
            if (isset($exact[$v])) return $v;
            foreach ($stems as $st) {
                if (strlen($st) >= 4 && str_contains($v, $st)) return $st;
            }
        }
    }

    // Adjacent words joined: "tang ina", "pak yu", "son of a bitch", "putang ina mo"
    $n = count($words);
    for ($i = 0; $i < $n; $i++) {
        $a = $words[$i][0] ?? '';
        if ($a === '') continue;
        $pair = $a . ($words[$i + 1][0] ?? '');
        $trio = $pair . ($words[$i + 2][0] ?? '');
        $quad = $trio . ($words[$i + 3][0] ?? '');
        foreach ([$pair, $trio, $quad] as $j) {
            if ($j !== $a && isset($phrases[$j])) return $j;
        }
    }

    return null;
}

/** Friendly message shown to the sender. */
function chat_bad_word_message(): string
{
    return "Please keep it respectful — your message contains language that isn't allowed on SafeTrade.";
}

/**
 * System-wide guard. Call once on a POST request: scans EVERY text field
 * (titles, descriptions, comments, posts, group names, reviews, meet-up notes...).
 * If a bad word is found nothing is saved: the user is sent back to the page they
 * came from with an error message, and the attempt is written to the audit log.
 */
function wf_guard_request(int $userId): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return;

    // Fields that are never free text written by the user.
    $skip = ['csrf_token', 'action', 'sub_action', 'back', 'password', 'password_confirm', 'current_password',
             'new_password', 'confirm_password', 'join_code', 'icon', 'invited_by', 'vin', 'token'];

    $found = null;
    $walk = function ($value, string $key) use (&$walk, &$found, $skip): void {
        if ($found !== null || in_array($key, $skip, true)) return;
        if (is_array($value)) {
            foreach ($value as $k => $v) $walk($v, (string) $k);
            return;
        }
        if (is_string($value) && trim($value) !== '') {
            $hit = chat_find_bad_word($value);
            if ($hit !== null) $found = $hit;
        }
    };
    foreach ($_POST as $k => $v) $walk($v, (string) $k);

    if ($found === null) return;

    try {
        audit_log($userId, 'user.chat.blocked_word', 'post', 0, 'matched=' . $found . ' action=' . (string) ($_POST['action'] ?? ''));
    } catch (Throwable $e) { /* never break the page because of logging */ }

    flash_set('error', chat_bad_word_message());

    // Back to the page the form was on (same site only).
    $target = '/dashboard.php';
    $ref = parse_url((string) ($_SERVER['HTTP_REFERER'] ?? ''));
    if (is_array($ref) && !empty($ref['path'])) {
        $refHost = strtolower((string) ($ref['host'] ?? ''));
        $myHost  = strtolower(explode(':', (string) ($_SERVER['HTTP_HOST'] ?? ''))[0]);
        if ($refHost === '' || $refHost === $myHost) {
            $path = (string) $ref['path'] . (isset($ref['query']) ? '?' . $ref['query'] : '');
            $base = rtrim(defined('BASE_URL') ? BASE_URL : '', '/');
            if ($base !== '' && strpos($path, $base) === 0) $path = substr($path, strlen($base));
            if ($path !== '' && $path[0] === '/') $target = $path;
        }
    }
    redirect($target);
}