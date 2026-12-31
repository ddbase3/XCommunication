<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of XCommunication for BASE3 Framework.
 *
 * XCommunication delivers communication posts to Tumblr.
 * Its publisher implements CommunicationFoundation contracts.
 * Provider-specific delivery uses the existing service APIs.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de
 ***********************************************************************/


$vendor = getenv('BASE3_TEST_COMPOSER_AUTOLOAD');
if ($vendor === false || !is_file($vendor)) {
	throw new RuntimeException('BASE3_TEST_COMPOSER_AUTOLOAD must name vendor/autoload.php.');
}
require_once $vendor;
require_once dirname(__DIR__, 2) . '/CommunicationFoundation/test/bootstrap.php';

spl_autoload_register(static function (string $class): void {
	$prefix = 'Base3\\XCommunication\\';
	if (str_starts_with($class, $prefix)) {
		$file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		if (is_file($file)) {
			require $file;
		}
	}
}, true, true);

spl_autoload_register(static function(string $class): void {
	$prefix = 'Base3\\CredentialFoundation\\';
	if (str_starts_with($class,$prefix)) {
		$file=dirname(__DIR__,2).'/CredentialFoundation/src/'.str_replace('\\','/',substr($class,strlen($prefix))).'.php';
		if (is_file($file)) require $file;
	}
},true,true);
