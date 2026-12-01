<?php

namespace Magento\Framework {
	class Filesystem
	{
		private $root;

		public function __construct($root)
		{
			$this->root = $root;
		}

		public function getDirectoryRead($code)
		{
			return $this;
		}

		public function getAbsolutePath($path = '')
		{
			return $this->root . '/' . $path;
		}
	}
}

namespace Magento\Framework\App\Filesystem {
	class DirectoryList
	{
		const VAR_DIR = 'var';
	}
}

namespace Magento\Framework\App {
	class ObjectManager
	{
		private static $instance;

		private $services;

		public function __construct(array $services)
		{
			$this->services = $services;
		}

		public static function setInstance(ObjectManager $instance)
		{
			self::$instance = $instance;
		}

		public static function getInstance()
		{
			return self::$instance;
		}

		public function get($type)
		{
			return $this->services[$type];
		}
	}
}
