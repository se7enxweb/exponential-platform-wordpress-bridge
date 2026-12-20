<?php
$uri = $_SERVER['REQUEST_URI'];
if (strncmp($uri, '/blog/redirect', strlen('/blog/redirect')) === 0) {
    wp_redirect('https://www.example.com/blog/target/', 301);
    exit;
}
if (strncmp($uri, '/blog/die', strlen('/blog/die')) === 0) {
    wp_die('Sorry, you are not allowed to do that.', '', ['response' => 403]);
}
if (strncmp($uri, '/blog/fatal', strlen('/blog/fatal')) === 0) {
    echo 'half a page';
    require __DIR__ . '/redeclare.php';
}
if (strncmp($uri, '/blog/missing', strlen('/blog/missing')) === 0) {
    status_header(404);
}
date_default_timezone_set('UTC');
chdir('/');
echo '<html><body>Fake WordPress: ' . htmlspecialchars($uri) . '</body></html>';
