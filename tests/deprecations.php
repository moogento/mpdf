<?php

/**
 * Renders documents with every PHP error turned into an exception, as Magento's ErrorHandler does.
 *
 * Usage: php -d allow_url_fopen=0 tests/deprecations.php [path/to/vendor/autoload.php]
 * Needs ext-gd, ext-mbstring and ext-curl. Exits non-zero on any failure.
 */

error_reporting(E_ALL);

set_error_handler(function ($severity, $message, $file, $line) {
	if (!(error_reporting() & $severity)) {
		return false;
	}
	throw new \ErrorException($message . ' in ' . basename($file) . ':' . $line, 0, $severity, $file, $line);
});

require isset($argv[1]) ? $argv[1] : __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/magento-stubs.php';

spl_autoload_register(function ($class) {
	if (strpos($class, 'Mpdf\\') === 0) {
		$file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, 5)) . '.php';
		if (is_file($file)) {
			require $file;
		}
	}
}, true, true);

$work = sys_get_temp_dir() . '/mpdf-deprecations-' . getmypid();
mkdir($work . '/fixtures', 0777, true);

\Magento\Framework\App\ObjectManager::setInstance(new \Magento\Framework\App\ObjectManager([
	\Magento\Framework\Filesystem::class => new \Magento\Framework\Filesystem($work),
]));

$capture = function (callable $writer) {
	ob_start();
	$writer();
	return ob_get_clean();
};

$solid = imagecreatetruecolor(20, 20);
imagefill($solid, 0, 0, imagecolorallocate($solid, 200, 10, 10));

$alpha = imagecreatetruecolor(20, 20);
imagealphablending($alpha, false);
imagesavealpha($alpha, true);
imagefill($alpha, 0, 0, imagecolorallocatealpha($alpha, 0, 0, 0, 60));

$palette = imagecreate(20, 20);
$transparent = imagecolorallocate($palette, 0, 255, 0);
imagecolorallocate($palette, 0, 0, 255);
imagecolortransparent($palette, $transparent);

$interlaced = imagecreatetruecolor(20, 20);
imageinterlace($interlaced, true);

// 8x8 baseline JPEG with four components, which GD cannot write itself.
$cmykJpeg = "\xFF\xD8"
	. "\xFF\xDB\x00\x43\x00" . str_repeat("\x01", 64)
	. "\xFF\xC0\x00\x14\x08\x00\x08\x00\x08\x04\x01\x11\x00\x02\x11\x00\x03\x11\x00\x04\x11\x00"
	. "\xFF\xC4\x00\x14\x00\x01" . str_repeat("\x00", 16)
	. "\xFF\xC4\x00\x14\x10\x01" . str_repeat("\x00", 16)
	. "\xFF\xDA\x00\x0E\x04\x01\x00\x02\x00\x03\x00\x04\x00\x00\x3F\x00"
	. "\x00\xFF\xD9";

$images = [
	'gif' => $capture(function () use ($solid) {
		imagegif($solid);
	}),
	'alpha' => $capture(function () use ($alpha) {
		imagepng($alpha);
	}),
	'palette' => $capture(function () use ($palette) {
		imagepng($palette);
	}),
	'interlaced' => $capture(function () use ($interlaced) {
		imagepng($interlaced);
	}),
	'opaque' => $capture(function () use ($solid) {
		imagepng($solid);
	}),
	'wbmp' => $capture(function () use ($solid) {
		imagewbmp($solid);
	}),
	'cmyk' => $cmykJpeg,
];
foreach ($images as $name => $bytes) {
	file_put_contents($work . '/fixtures/' . $name, $bytes);
}

$render = function ($html, array $config = []) use ($images) {
	$mpdf = new \Mpdf\Mpdf($config);
	$mpdf->imageVars = $images;
	$mpdf->WriteHTML($html);
	$pdf = $mpdf->Output('', 'S');
	if (strpos($pdf, '%PDF-') !== 0) {
		throw new \RuntimeException('Output is not a PDF');
	}
};

$image = function ($name, array $config = []) use ($render) {
	$render('<img src="var:' . $name . '" width="40">', $config);
};

$words = str_repeat('Lorem ipsum dolor sit amet AVAV To. ', 5);

$gradient = function ($css, array $config = []) use ($render) {
	$render('<div style="background:' . $css . ';height:20mm">gradient</div>', $config);
};

$cases = [
	'GIF image' => function () use ($image) {
		$image('gif');
	},
	'PNG with alpha channel' => function () use ($image) {
		$image('alpha');
	},
	'interlaced PNG' => function () use ($image) {
		$image('interlaced');
	},
	'palette PNG with transparent colour' => function () use ($image) {
		$image('palette');
	},
	'PNG converted to CMYK' => function () use ($image) {
		$image('opaque', ['restrictColorSpace' => 3]);
	},
	'image type only GD recognises' => function () use ($image) {
		$image('wbmp');
	},
	'CMYK JPEG converted to RGB' => function () use ($image) {
		$image('cmyk', ['restrictColorSpace' => 2]);
	},
	'remote content over cURL' => function () use ($work) {
		$fetcher = new \Mpdf\RemoteContentFetcher(new \Mpdf\Mpdf(), new \Psr\Log\NullLogger());
		if ($fetcher->getFileContentsByCurl('file://' . $work . '/fixtures/gif') === '') {
			throw new \RuntimeException('Nothing fetched');
		}
	},
	'stylesheet over cURL' => function () use ($work) {
		if (ini_get('allow_url_fopen')) {
			throw new \RuntimeException('Run with -d allow_url_fopen=0');
		}
		$manager = new \ReflectionProperty(\Mpdf\Mpdf::class, 'cssManager');
		$method = new \ReflectionMethod(\Mpdf\CssManager::class, 'getFileContents');
		if (PHP_VERSION_ID < 80100) {
			$manager->setAccessible(true);
			$method->setAccessible(true);
		}
		$mpdf = new \Mpdf\Mpdf();
		$mpdf->basepathIsLocal = false;
		$method->invoke($manager->getValue($mpdf), $work . '/missing.css');
	},
	'missing stylesheet on a URL without a host' => function () use ($work) {
		$manager = new \ReflectionProperty(\Mpdf\Mpdf::class, 'cssManager');
		$method = new \ReflectionMethod(\Mpdf\CssManager::class, 'getFileContents');
		if (PHP_VERSION_ID < 80100) {
			$manager->setAccessible(true);
			$method->setAccessible(true);
		}
		$mpdf = new \Mpdf\Mpdf();
		$mpdf->basepathIsLocal = true;
		$method->invoke($manager->getValue($mpdf), 'file://' . $work . '/missing.css');
	},
	'small caps with a core font' => function () use ($render, $words) {
		$render('<p style="font-variant:small-caps">Café ' . $words . '</p>', ['mode' => 'c']);
	},
	'kerning with a core font' => function () use ($render, $words) {
		$render('<p style="font-kerning:normal">' . $words . '</p>', ['mode' => 'c', 'useKerning' => true]);
	},
	'blurred box shadow' => function () use ($render) {
		$render('<div style="box-shadow:2mm 2mm 2mm #888;border-radius:2mm">shadow</div>');
	},
	'blurred box shadow in CMYK' => function () use ($render) {
		$render('<div style="box-shadow:2mm 2mm 2mm #888;border-radius:2mm">shadow</div>', ['restrictColorSpace' => 3]);
	},
	'blurred box shadow in gray' => function () use ($render) {
		$render('<div style="box-shadow:2mm 2mm 2mm #888;border-radius:2mm">shadow</div>', ['restrictColorSpace' => 1]);
	},
	'gray gradient' => function () use ($gradient) {
		$gradient('linear-gradient(to right, red, blue)', ['restrictColorSpace' => 1]);
	},
	'SVG gradient with percentages' => function () use ($render) {
		$render('<svg width="100" height="100" xmlns="http://www.w3.org/2000/svg"><defs>'
			. '<radialGradient id="r" cx="50%" cy="50%" r="50%"><stop offset="0%" stop-color="#fff"/><stop offset="100%" stop-color="#000"/></radialGradient>'
			. '<linearGradient id="l" x1="0%" y1="0%" x2="100%" y2="0%"><stop offset="0%" stop-color="#fff"/><stop offset="100%" stop-color="#000"/></linearGradient>'
			. '</defs><rect width="40" height="40" fill="url(#r)"/><rect y="50" width="40" height="40" fill="url(#l)"/></svg>');
	},
	'decimal aligned table cell' => function () use ($render) {
		$render('<table><tr><td align="char" char=".">12.5</td></tr></table>');
	},
	'option without a value' => function () use ($render) {
		$render('<select><option>one</option></select>');
	},
	'option without a value in an active form' => function () use ($render) {
		$render('<form><select name="s"><option>one</option></select></form>', ['useActiveForms' => true]);
	},
	'text circle without a font size' => function () use ($render) {
		$render('<textcircle r="20mm" top-text="top" bottom-text="bottom"/>');
	},
	'Supplementary Multilingual Plane font' => function () use ($render) {
		$render('<p style="font-family:mph2bdamase">&#x10330;&#x10331;&#x10332;</p>');
	},
];

$failed = 0;
foreach ($cases as $name => $case) {
	$level = ob_get_level();
	$error = null;
	try {
		$case();
	} catch (\Throwable $e) {
		$error = $e->getMessage();
		$failed++;
	}
	while (ob_get_level() > $level) {
		ob_end_clean();
	}
	echo $error === null ? "ok   $name\n" : "FAIL $name: $error\n";
}

$files = new \RecursiveIteratorIterator(
	new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
	\RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($files as $file) {
	$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
}
rmdir($work);

printf("\n%d of %d cases failed on PHP %s\n", $failed, count($cases), PHP_VERSION);
exit($failed ? 1 : 0);
