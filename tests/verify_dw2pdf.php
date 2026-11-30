<?php
/**
 * Verify caption references with mPDF from a DW2PDF checkout.
 *
 * Usage: php tests/verify_dw2pdf.php
 * Set DOKUWIKI_DW2PDF_DIR if the checkout is not alongside this plugin.
 */

if (PHP_SAPI !== 'cli') {
    exit("This script must be run from the command line.\n");
}

$dw2pdfDir = getenv('DOKUWIKI_DW2PDF_DIR') ?: dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'dokuwiki-plugin-dw2pdf';
$autoload = $dw2pdfDir . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
if (!is_file($autoload)) {
    fwrite(STDERR, "DW2PDF dependencies not found. Set DOKUWIKI_DW2PDF_DIR to a DW2PDF checkout with vendor dependencies.\n");
    exit(1);
}
require $autoload;

define('DOKU_LEXER_ENTER', 1);
define('DOKU_LEXER_MATCHED', 2);
define('DOKU_LEXER_UNMATCHED', 3);
define('DOKU_LEXER_EXIT', 4);
define('DOKU_LEXER_SPECIAL', 5);

class DokuWiki_Syntax_Plugin {
    public function getConf($name) { return false; }
    public function getLang($name) { return $name; }
}
class Doku_Renderer {
    public $doc = '';
    public function _xmlEntities($text) { return htmlspecialchars($text, ENT_QUOTES, 'UTF-8'); }
}
class renderer_plugin_dw2pdf extends Doku_Renderer {}

require __DIR__ . '/../syntax/caption.php';
require __DIR__ . '/../syntax/reference.php';

function check($condition, $message) {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function caption($plugin, $renderer, $type, $label) {
    $plugin->render('xhtml', $renderer, [DOKU_LEXER_ENTER, $type . ' ' . $label]);
    $plugin->render('xhtml', $renderer, [DOKU_LEXER_MATCHED, '<caption>']);
    $renderer->doc .= 'Example';
    $plugin->render('xhtml', $renderer, [DOKU_LEXER_MATCHED, '</caption>']);
    $plugin->render('xhtml', $renderer, [DOKU_LEXER_EXIT, $type]);
}

function reference($plugin, $renderer, $label) {
    $renderer->doc .= '<p>Reference ';
    $plugin->render('xhtml', $renderer, [DOKU_LEXER_SPECIAL, $label]);
    $renderer->doc .= '</p>';
}

$ID = 'first:page';
$caption_labels = [];
$captionPlugin = new syntax_plugin_caption_caption();
$referencePlugin = new syntax_plugin_caption_reference();
$first = new renderer_plugin_dw2pdf();
caption($captionPlugin, $first, 'figure', 'first');
reference($referencePlugin, $first, 'eniac');
caption($captionPlugin, $first, 'figure', 'eniac');
reference($referencePlugin, $first, 'eniac');
$firstAnchor = syntax_plugin_caption_caption::pdfAnchor('eniac');
check(strpos($first->doc, '<a href="#' . $firstAnchor . '">2</a>') !== false, 'Forward reference did not resolve to figure 2');
check(substr_count($first->doc, '<a href="#' . $firstAnchor . '">2</a>') === 2, 'Backward reference did not resolve to figure 2');
check(strpos($first->doc, '<a name="' . $firstAnchor . '"></a>') !== false, 'Figure anchor missing');

$ID = 'second:page';
$caption_labels = [];
$captionPlugin = new syntax_plugin_caption_caption();
$second = new renderer_plugin_dw2pdf();
foreach (['figure' => 'eniac', 'table' => 'TableA', 'codeblock' => 'code', 'fileblock' => 'file'] as $type => $label) {
    caption($captionPlugin, $second, $type, $label);
    reference($referencePlugin, $second, $label);
}
$secondAnchor = syntax_plugin_caption_caption::pdfAnchor('eniac');
check($firstAnchor !== $secondAnchor, 'Identical labels on different pages share an anchor');

$plain = new Doku_Renderer();
$caption_labels = [];
$captionPlugin = new syntax_plugin_caption_caption();
caption($captionPlugin, $plain, 'figure', 'Example');
reference($referencePlugin, $plain, 'Example');
check(strpos($plain->doc, 'id="Example"') !== false, 'XHTML caption ID changed');
check(strpos($plain->doc, 'href="#Example">1</a>') !== false, 'XHTML reference changed');
check(strpos($plain->doc, 'name="plugin_caption_') === false, 'PDF anchor leaked into XHTML');

$pdf = new \Mpdf\Mpdf(['tempDir' => sys_get_temp_dir()]);
$pdf->WriteHTML($first->doc);
$pdf->AddPage();
$pdf->WriteHTML($second->doc);
$output = $pdf->Output('', 'S');
check(strpos($output, '/Subtype /Link') !== false, 'PDF has no link annotations');
foreach ([[$firstAnchor, 1], [$secondAnchor, 2]] as $target) {
    list($anchor, $page) = $target;
    check(isset($pdf->internallink['#' . $anchor]), 'PDF reference missing for ' . $anchor);
    $link = $pdf->internallink['#' . $anchor];
    check($pdf->links[$link][0] === $page, 'PDF reference points to the wrong page for ' . $anchor);
}
foreach (['TableA', 'code', 'file'] as $label) {
    $anchor = syntax_plugin_caption_caption::pdfAnchor($label);
    check(isset($pdf->internallink['#' . $anchor]), 'PDF reference missing for ' . $label);
    $link = $pdf->internallink['#' . $anchor];
    check($pdf->links[$link][0] === 2, 'PDF reference points to the wrong page for ' . $label);
}
echo "DW2PDF CAPTION REFERENCE CHECKS PASSED\n";
