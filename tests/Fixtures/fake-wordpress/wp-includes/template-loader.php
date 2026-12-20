<?php
$uri = $_SERVER['REQUEST_URI'];
if (str_starts_with($uri, '/blog/redirect')) {
    wp_redirect('https://www.example.com/blog/target/', 301);
    exit;
}
if (str_starts_with($uri, '/blog/die')) {
    wp_die('Sorry, you are not allowed to do that.', '', ['response' => 403]);
}
if (str_starts_with($uri, '/blog/fatal')) {
    echo 'half a page';
    require __DIR__ . '/redeclare.php';
}
if (str_starts_with($uri, '/blog/missing')) {
    status_header(404);
}
date_default_timezone_set('UTC');
chdir('/');
echo '<html><body>Fake WordPress: ' . htmlspecialchars($uri) . '</body></html>';
