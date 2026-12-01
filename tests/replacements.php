<?php
/** Read-only replacement checks; run with wp eval-file or pass a WordPress core directory. */
if (!defined('ABSPATH') && !empty($argv[1])) {
    define('ABSPATH', rtrim(realpath($argv[1]), '/').'/');
    define('WPINC', 'wp-includes');
    require ABSPATH.WPINC.'/functions.php';
    require __DIR__.'/../includes/class-csm-support.php';
    require __DIR__.'/../includes/class-csm-database.php';
}
if (!defined('ABSPATH') || !class_exists('CSM_Support')) { throw new RuntimeException('Load WordPress and Trickle first.'); }
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) { throw new RuntimeException($label); }
    $checks++; echo "PASS $label\n";
};
$pairs = ['https://source.test' => 'https://destination.test', '/www/wp-content' => '/local/content', '/www/' => '/local/'];
$malformed = 'a:1:{s:3:"old";s:999:"legacy";}';
$check(CSM_Support::replace($malformed, $pairs) === $malformed, 'Unrelated malformed serialization remains byte-for-byte intact');
$check(CSM_Support::replace('C:7:"Unknown":3:{old}', $pairs) === 'C:7:"Unknown":3:{old}', 'Unrelated unsupported serialization remains intact');
$check(CSM_Support::replace('unchanged', $pairs) === 'unchanged', 'Unrelated plain values remain intact');
$check(CSM_Support::replace($malformed, []) === $malformed, 'Disabled replacements leave malformed values intact');
$nested = serialize(['url' => 'https://source.test/page', 'path' => '/www/wp-content/uploads', 'legacy' => $malformed, 'nested' => serialize(['url' => 'https://source.test/nested'])]);
$actual = unserialize(CSM_Support::replace($nested, $pairs), ['allowed_classes' => false]);
$check($actual['url'] === 'https://destination.test/page', 'Serialized string lengths follow URL replacement');
$check($actual['path'] === '/local/content/uploads', 'Longest path match wins without cascading');
$check($actual['legacy'] === $malformed, 'Changed parent preserves unrelated malformed nested string');
$check(unserialize($actual['nested'])['url'] === 'https://destination.test/nested', 'Nested serialized values remain valid');
$targeted = 'a:1:{s:3:"url";s:999:"https://source.test";}';
$threw = false;
try { CSM_Support::replace($targeted, $pairs); } catch (RuntimeException $e) { $threw = true; }
$check($threw, 'Targeted malformed serialization still stops rather than corrupting data');
class Trickle_Replacement_Fixture {
    public string $url = 'https://source.test/object';
    public function __wakeup(): void { $GLOBALS['trickle_replacement_wakeup'] = true; }
}
$record = CSM_Support::replace(serialize(new Trickle_Replacement_Fixture()), $pairs);
$actual = (array)unserialize($record, ['allowed_classes' => false]);
$check($actual['url'] === 'https://destination.test/object' && empty($GLOBALS['trickle_replacement_wakeup']), 'Object records are rewritten without instantiation');
echo "$checks replacement checks passed.\n";

$src = ['url'=>'https://source.test/site','home'=>'https://source.test','root'=>'/srv/wp/','content'=>'/srv/wp/wp-content'];
$dst = ['url'=>'https://target.test/site','home'=>'https://target.test','root'=>'/dev/wp/','content'=>'/dev/wp/wp-content'];
$defaults = CSM_Database::replacement_pairs($src,$dst,[]);
$check(CSM_Support::replace('http://source.test/site/a https://source.test/b //source.test/c',$defaults)==='https://target.test/site/a https://target.test/b //target.test/c','Default mappings cover HTTP, HTTPS and protocol-relative URLs');
$json = '{"url":"https:\\/\\/source.test\\/site\\/a","other":12}';
$check(json_decode(CSM_Support::replace($json,$defaults),true)['url']==='https://target.test/site/a','JSON escaped URLs are replaced without rewriting unrelated JSON');
$nested = serialize(['json'=>$json,'url'=>'http://source.test/site/x']);
$v=unserialize(CSM_Support::replace($nested,$defaults));
$check(json_decode($v['json'],true)['url']==='https://target.test/site/a' && $v['url']==='https://target.test/site/x','Escaped URL replacements preserve enclosing serialization lengths');

// WP Migrate DB retained slash-escaped serialized find/replace settings inside another serialized option.
$legacy = addslashes(serialize(['replace_old'=>['https://source.test','/www/'],'replace_new'=>['https://old-local.test', '/old/local/'], 'edge'=>"quote' and \\ and \0"]));
$record = serialize(['find_replace_pairs'=>$legacy,'untouched'=>"quote' and \\ and \0"]);
$rewritten = CSM_Support::replace($record, $pairs);
$outer = unserialize($rewritten, ['allowed_classes'=>false]);
$inner = unserialize(stripslashes($outer['find_replace_pairs']), ['allowed_classes'=>false]);
$check($inner['replace_old'] === ['https://destination.test','/local/'], 'Nested slash-escaped serialization rewrites URLs and filesystem paths');
$check($outer['untouched'] === "quote' and \\ and \0", 'Nested escaped replacement preserves unrelated quotes, backslashes and NUL bytes');
$check($inner['edge'] === "quote' and \\ and \0", 'Slash-escaped payload preserves quotes, backslashes and NUL bytes');
$check($outer['find_replace_pairs'] === addslashes(serialize($inner)), 'Nested serialization retains its exact slash-escaping convention');
$check(CSM_Support::replace($legacy, []) === $legacy, 'Disabled replacement preserves slash-escaped values');
$escapedObject = addslashes(serialize(new Trickle_Replacement_Fixture()));
$rewrittenObject = CSM_Support::replace($escapedObject, $pairs);
$object = (array)unserialize(stripslashes($rewrittenObject), ['allowed_classes'=>false]);
$check($object['url'] === 'https://destination.test/object' && empty($GLOBALS['trickle_replacement_wakeup']), 'Slash-escaped object rewriting does not instantiate objects');
$threw = false;
try { CSM_Support::replace(addslashes($targeted), $pairs); } catch (RuntimeException $e) { $threw = true; }
$check($threw, 'Targeted malformed slash-escaped serialization still stops safely');

$valid = serialize(['url'=>"https://source.test/\\\\cache",'quote'=>'"']);
$expected = ['url'=>"https://destination.test/\\\\cache",'quote'=>'"'];
$check(unserialize(CSM_Support::replace($valid, $pairs), ['allowed_classes'=>false]) === $expected, 'Valid ordinary serialization keeps literal escaping rather than using the fallback');
