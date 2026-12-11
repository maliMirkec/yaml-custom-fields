<?php
/**
 * Integration: lists a writer can reorder in the post editor
 *
 * Sections, file lists and picked values save in the order of their inputs,
 * so the markup only has to mark each list as sortable and give every item
 * move buttons, the keyboard way to do what dragging does.
 */

namespace YamlCF\Tests\Integration;

use YamlCF\Tests\WPTestCase;

class ReorderableListsTest extends WPTestCase {
	const SCHEMA = <<<'YAML'
fields:
  - name: sections
    label: Sections
    type: block
    list: true
    blocks:
      - name: feature
        label: Feature
        fields:
          - name: title
            label: Title
            type: string
  - name: downloads
    label: Downloads
    type: file
    list: true
  - name: topics
    label: Topics
    type: taxonomy
    multiple: true
    options:
      taxonomy: category
  - name: main_topic
    label: Main topic
    type: taxonomy
    options:
      taxonomy: category
YAML;

	public function setUp(): void {
		parent::setUp();
		update_option('yaml_cf_schemas', ['single.php' => self::SCHEMA]);
		update_option('yaml_cf_template_settings', ['single.php' => true]);
		add_filter('yaml_cf_picker_threshold', [$this, 'lowThreshold']);
	}

	public function tearDown(): void {
		remove_filter('yaml_cf_picker_threshold', [$this, 'lowThreshold']);
		parent::tearDown();
	}

	public function lowThreshold() {
		return 2;
	}

	private function render($post_id) {
		ob_start();
		\YAML_Custom_Fields::get_instance()->render_schema_meta_box(get_post($post_id));
		return ob_get_clean();
	}

	private function createFile() {
		return self::factory()->attachment->create_object([
			'file' => 'download.pdf',
			'post_mime_type' => 'application/pdf',
		], 0, ['post_title' => 'Download']);
	}

	private function createTerms() {
		$ids = [];
		foreach (['Alpha', 'Beta', 'Gamma'] as $name) {
			$ids[$name] = self::factory()->term->create(['taxonomy' => 'category', 'name' => $name]);
		}
		return $ids;
	}

	public function testSectionsCanBeDraggedByAHandle() {
		$this->actingAs($this->createTestUser('administrator'));
		$post_id = $this->createTestPost();
		update_post_meta($post_id, '_yaml_cf_data', [
			'sections' => [
				['type' => 'feature', 'title' => 'One'],
				['type' => 'feature', 'title' => 'Two'],
			],
		]);

		$html = $this->render($post_id);

		$this->assertStringContainsString('yaml-cf-block-list is-sortable', $html);
		$this->assertSame(2, substr_count($html, 'yaml-cf-block-drag-handle'));
		$this->assertSame(2, substr_count($html, 'yaml-cf-move-up'));
	}

	public function testFileListCanBeReorderedAndKeepsOrder() {
		$this->actingAs($this->createTestUser('administrator'));
		$first = $this->createFile();
		$second = $this->createFile();
		$post_id = $this->createTestPost();
		update_post_meta($post_id, '_yaml_cf_data', ['downloads' => [$second, $first]]);

		$html = $this->render($post_id);

		$this->assertStringContainsString('yaml-cf-file-list-items is-sortable', $html);
		$this->assertSame(2, substr_count($html, 'yaml-cf-move-file-up'));
		$this->assertSame(2, substr_count($html, 'yaml-cf-move-file-down'));
		$this->assertLessThan(
			strpos($html, 'value="' . $first . '"'),
			strpos($html, 'value="' . $second . '"')
		);
	}

	public function testPickedValuesCanBeReorderedAndKeepOrder() {
		$this->actingAs($this->createTestUser('administrator'));
		$terms = $this->createTerms();
		$post_id = $this->createTestPost();
		update_post_meta($post_id, '_yaml_cf_data', ['topics' => [$terms['Gamma'], $terms['Alpha']]]);

		$html = $this->render($post_id);

		$this->assertStringContainsString('yaml-cf-picker-selected is-sortable', $html);
		$this->assertStringContainsString('Move Gamma earlier', $html);
		$this->assertStringContainsString('Move Alpha later', $html);
		$this->assertLessThan(strpos($html, 'Alpha'), strpos($html, 'Gamma'));
	}

	public function testSingleValuePickerHasNothingToReorder() {
		$this->actingAs($this->createTestUser('administrator'));
		$terms = $this->createTerms();
		$post_id = $this->createTestPost();
		update_post_meta($post_id, '_yaml_cf_data', ['main_topic' => $terms['Beta']]);

		$html = $this->render($post_id);

		$this->assertStringContainsString('Beta', $html);
		$this->assertStringNotContainsString('Move Beta earlier', $html);
		$this->assertSame(1, substr_count($html, 'yaml-cf-picker-selected is-sortable'));
	}
}
