<?php
/**
 * ClientAppSettings for the 2016 desktop and Android clients.
 *
 * settings.json is the original WayBack client flag table merged with the
 * 2016L desktop ClientSettings/ClientAppSettings.json so the Android client
 * gets the same 2016 core GUI / touch / chat flags as the Windows client.
 */
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
readfile(__DIR__ . '/settings.json');
