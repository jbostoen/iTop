<?php

/*
 * @copyright   Copyright (C) 2010-2026 Combodo SAS
 * @license     http://opensource.org/licenses/AGPL-3.0
 */

namespace Combodo\iTop\Test\UnitTest\Core\ConditionalFlags;

use Combodo\iTop\Core\ConditionalFlags\ConditionalFlagsBootstrap;
use Combodo\iTop\Core\ConditionalFlags\RuleLoader;
use Combodo\iTop\Core\ConditionalFlags\RuleRegistry;
use Combodo\iTop\Test\UnitTest\ItopTestCase;
use InvalidArgumentException;

class RuleLoaderTest extends ItopTestCase {

	protected function setUp(): void {
		parent::setUp();
		RuleRegistry::SetClassRegisteredHook(null);
		RuleRegistry::Reset();
	}

	protected function tearDown(): void {
		RuleRegistry::Reset();
		parent::tearDown();
	}

	protected function Rule(string $sId): array {
		return ['id' => $sId, 'when' => ['attribute' => 'a', 'value' => 1], 'then' => [['mandatory' => 'b']]];
	}

	public function testLoadFromArray(): void {
		$iCount = RuleLoader::LoadFromArray(['Ticket' => [$this->Rule('one'), $this->Rule('two')], 'Person' => [$this->Rule('three')]]);

		$this->assertSame(3, $iCount);
		$this->assertCount(2, RuleRegistry::GetRules('Ticket'));
		$this->assertCount(1, RuleRegistry::GetRules('Person'));
	}

	public function testLoadFromFile(): void {
		$sFile = tempnam(sys_get_temp_dir(), 'cf');
		file_put_contents($sFile, '<?php return '.var_export(['Ticket' => [$this->Rule('from-file')]], true).';');
		try {
			$this->assertSame(1, RuleLoader::LoadFromFile($sFile));
		}
		finally {
			unlink($sFile);
		}
		$this->assertCount(1, RuleRegistry::GetRules('Ticket'));
	}

	public function testBootstrapScansModuleFolders(): void {
		$sRoot = sys_get_temp_dir().'/cf-modules-'.uniqid();
		mkdir($sRoot.'/mod-a', 0777, true);
		mkdir($sRoot.'/mod-b', 0777, true);
		mkdir($sRoot.'/mod-c', 0777, true);
		file_put_contents($sRoot.'/mod-a/conditional_flags.php', '<?php return '.var_export(['Ticket' => [$this->Rule('a')]], true).';');
		file_put_contents($sRoot.'/mod-b/conditional_flags.php', '<?php return "broken";');
		try {
			$iCount = (new ConditionalFlagsBootstrap())->LoadModuleFiles($sRoot);
		}
		finally {
			foreach(['mod-a/conditional_flags.php', 'mod-b/conditional_flags.php'] as $sFile) {
				unlink($sRoot.'/'.$sFile);
			}
			rmdir($sRoot.'/mod-a');
			rmdir($sRoot.'/mod-b');
			rmdir($sRoot.'/mod-c');
			rmdir($sRoot);
		}

		// - The faulty file is skipped, the valid one is loaded.
		$this->assertSame(1, $iCount);
		$this->assertCount(1, RuleRegistry::GetRules('Ticket'));
	}

	public function testMissingFile(): void {
		$this->expectException(InvalidArgumentException::class);
		RuleLoader::LoadFromFile(sys_get_temp_dir().'/this-file-does-not-exist.php');
	}

	public function testMalformedDefinitions(): void {
		$this->expectException(InvalidArgumentException::class);
		RuleLoader::LoadFromArray(['Ticket' => 'not a list']);
	}

	public function testMalformedRule(): void {
		$this->expectException(InvalidArgumentException::class);
		RuleLoader::LoadFromArray(['Ticket' => [['id' => 'broken']]]);
	}
}
