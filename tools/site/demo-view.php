<?php

declare(strict_types=1);

// Reads a dashboard snapshot as JSON on stdin and prints the same "view" the
// status API sends (row HTML, stat cards, banner), rendered by the real
// DashboardView. The demo and screenshot tests use it so the rows are the ones
// users see, not a copy of the markup. Usage: php tools/site/demo-view.php < snapshot.json

require dirname(__DIR__, 2) . '/app/src/bootstrap.php';

$snapshot = json_decode((string) stream_get_contents(STDIN), true);
if (!is_array($snapshot)) {
    fwrite(STDERR, "demo-view: stdin is not a JSON snapshot\n");
    exit(1);
}
echo json_encode(\RunnerDeck\Presentation\DashboardView::pollView($snapshot), JSON_UNESCAPED_SLASHES);
