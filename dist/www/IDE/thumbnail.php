<?php
/**
 * IDE/thumbnail.php - thumbnail URL for one toolbox model.
 *
 * toolbox.js fetches /IDE/thumbnails/<id>.png and assigns the *text* it gets
 * back to the <img> src, so this answers with a URL rather than image bytes.
 * Every local model uses the same placeholder picture.
 */

require_once __DIR__ . '/../inc/site.php';

header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

echo wb14_site_url() . '/images/IDE/model-placeholder.png';
