<?php
/**
 * Main Plugin Class tests using Brain/Monkey
 *
 * @package Shift8\GravitySAP\Tests\Unit
 */

namespace Shift8\GravitySAP\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

/**
 * Test the main Shift8_GravitySAP class methods using Brain/Monkey
 */
class MainPluginTest extends TestCase {

    /**
     * Plugin instance for testing
     *
     * @var Shift8_GravitySAP
     */
    protected $plugin;

    /**
     * Set up before each test
     */
    public function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        
        // Setup global test options
        global $_test_options;
        $_test_options = array();
        
        // Mock basic WordPress functions
        Functions\when('plugin_dir_path')->justReturn('/test/plugin/path/');
        Functions\when('plugin_dir_url')->justReturn('http://example.com/wp-content/plugins/test-plugin/');
        Functions\when('plugin_basename')->justReturn('test-plugin/test-plugin.php');
        Functions\when('get_option')->justReturn('0'); // Mock debug setting as disabled by default
        Functions\when('get_transient')->justReturn(false); // Mock transient as not cached by default
        Functions\when('set_transient')->justReturn(true); // Mock transient setting
        Functions\when('delete_transient')->justReturn(true); // Mock transient deletion
        Functions\when('rgar')->alias(function($array, $key, $default = '') { return isset($array[$key]) ? $array[$key] : $default; });
        
        // Get plugin instance
        $this->plugin = \Shift8_GravitySAP::get_instance();
    }

    /**
     * Tear down after each test
     */
    public function tearDown(): void {
        Monkey\tearDown();
        parent::tearDown();
    }

    /**
     * Test plugin singleton pattern
     */
    public function test_singleton_pattern() {
        $instance1 = \Shift8_GravitySAP::get_instance();
        $instance2 = \Shift8_GravitySAP::get_instance();
        
        $this->assertSame($instance1, $instance2, 'Plugin should follow singleton pattern');
        $this->assertInstanceOf('Shift8_GravitySAP', $instance1, 'Instance should be of correct type');
    }

    /**
     * Test plugin initialization
     */
    public function test_plugin_init() {
        // Mock get_option for debug logging - use when() for flexible call counts
        Functions\when('get_option')
            ->justReturn(array('sap_debug' => '0'));
        
        // Mock is_admin
        Functions\when('is_admin')->justReturn(false);
        
        // Mock is_plugin_active
        Functions\when('is_plugin_active')
            ->justReturn(true);
        
        // Mock add_action calls
        Functions\when('add_action')->justReturn(true);
        
        // Test that init can be called without errors
        $this->plugin->init();
        
        $this->assertTrue(true, 'Plugin init completed without errors');
    }

    /**
     * Test SAP B1 notification merge tags are replaced from entry meta
     */
    public function test_sap_merge_tags_replace_entry_meta() {
        $meta = array(
            'sap_b1_quotation_docnum' => '64',
            'sap_b1_quotation_docentry' => '64',
            'sap_b1_cardcode' => 'E00824',
            'sap_b1_contact_name' => 'Sherry E2e Test',
            'sap_b1_contact_internal_code' => '1618',
            'sap_b1_status' => 'success',
            'sap_b1_error' => '',
        );

        Functions\when('gform_get_meta')->alias(function($entry_id, $key) use ($meta) {
            return isset($meta[$key]) ? $meta[$key] : '';
        });

        $text = 'Quote {sap_quotation_number}, Entry {sap_quotation_docentry}, BP {sap_business_partner_code}, Contact {sap_contact_name} ({sap_contact_internal_code}), Status {sap_status}';
        $result = $this->plugin->replace_sap_merge_tags($text, array(), array('id' => 10), false, false, false, 'html');

        $this->assertSame(
            'Quote 64, Entry 64, BP E00824, Contact Sherry E2e Test (1618), Status success',
            $result,
            'Should replace SAP merge tags with entry meta values'
        );
    }

    /**
     * Test SAP B1 processed notification event is registered
     */
    public function test_sap_processed_notification_event_registered() {
        Functions\when('esc_html__')->alias(function($text) {
            return $text;
        });

        $events = $this->plugin->add_sap_notification_event(array(), array('id' => 10));

        $this->assertArrayHasKey('sap_b1_processed', $events, 'Should register SAP B1 processed notification event');
        $this->assertSame('SAP B1 Processed', $events['sap_b1_processed'], 'Should use expected event label');
    }

    /**
     * Test SAP merge-tag notifications wait for SAP processing
     */
    public function test_sap_merge_tag_notification_is_deferred_until_processing_completes() {
        $processing_complete = '0';
        Functions\when('gform_get_meta')->alias(function() use (&$processing_complete) {
            return $processing_complete;
        });

        $form = array(
            'id' => 8,
            'sap_integration_settings' => array('enabled' => '1'),
        );
        $notification = array(
            'event' => 'form_submission',
            'message' => 'SAP quotation: {sap_quotation_number}',
        );

        $this->assertTrue(
            $this->plugin->defer_sap_merge_tag_notifications(false, $notification, $form, array('id' => 93)),
            'SAP-dependent notifications should not send before SAP processing finishes'
        );

        $processing_complete = '1';

        $this->assertFalse(
            $this->plugin->defer_sap_merge_tag_notifications(false, $notification, $form, array('id' => 93)),
            'SAP-dependent notifications should be allowed after SAP processing finishes'
        );
    }

    /**
     * Test unrelated notifications keep the standard Gravity Forms timing
     */
    public function test_notification_without_sap_merge_tag_is_not_deferred() {
        Functions\when('gform_get_meta')->justReturn('0');

        $form = array(
            'id' => 8,
            'sap_integration_settings' => array('enabled' => '1'),
        );
        $notification = array(
            'event' => 'form_submission',
            'message' => '{all_fields}',
        );

        $this->assertFalse(
            $this->plugin->defer_sap_merge_tag_notifications(false, $notification, $form, array('id' => 93)),
            'Notifications without SAP merge tags should retain normal Gravity Forms behavior'
        );
    }

    /**
     * Test historical entries can still be resent after SAP already reached a final status
     */
    public function test_historical_entry_with_final_sap_status_is_not_deferred() {
        $meta = array(
            'sap_b1_processing_complete' => '',
            'sap_b1_status' => 'success',
        );
        Functions\when('gform_get_meta')->alias(function($entry_id, $key) use ($meta) {
            return isset($meta[$key]) ? $meta[$key] : '';
        });

        $form = array(
            'id' => 8,
            'sap_integration_settings' => array('enabled' => '1'),
        );
        $notification = array(
            'event' => 'form_submission',
            'message' => 'Quotation {sap_quotation_number}',
        );

        $this->assertFalse(
            $this->plugin->defer_sap_merge_tag_notifications(false, $notification, $form, array('id' => 86)),
            'A historical entry with completed SAP processing should remain manually resendable'
        );
    }

    /**
     * Test only standard notifications requiring SAP data are selected for deferred delivery
     */
    public function test_get_deferred_sap_notifications_selects_only_sap_dependent_form_notifications() {
        $form = array(
            'notifications' => array(
                'sap-standard' => array(
                    'id' => 'sap-standard',
                    'event' => 'form_submission',
                    'subject' => 'Quote {sap_quotation_number}',
                    'message' => '{all_fields}',
                ),
                'standard' => array(
                    'id' => 'standard',
                    'event' => 'form_submission',
                    'subject' => 'New submission',
                    'message' => '{all_fields}',
                ),
                'sap-custom-event' => array(
                    'id' => 'sap-custom-event',
                    'event' => 'sap_b1_processed',
                    'message' => 'Status {sap_status}',
                ),
            ),
        );

        $notifications = $this->plugin->get_deferred_sap_notifications($form);

        $this->assertSame(array('sap-standard'), array_keys($notifications));
    }

    /**
     * Test quotation failure does not prevent the SAP-dependent email
     */
    public function test_notification_can_send_after_processing_without_quotation_number() {
        $meta = array(
            'sap_b1_processing_complete' => '1',
            'sap_b1_status' => 'success',
            'sap_b1_quotation_docnum' => '',
        );
        Functions\when('gform_get_meta')->alias(function($entry_id, $key) use ($meta) {
            return isset($meta[$key]) ? $meta[$key] : '';
        });

        $form = array(
            'id' => 8,
            'sap_integration_settings' => array(
                'enabled' => '1',
                'create_quotation' => '1',
            ),
        );
        $notification = array(
            'event' => 'form_submission',
            'message' => 'Quotation {sap_quotation_number}',
        );

        $this->assertFalse(
            $this->plugin->defer_sap_merge_tag_notifications(false, $notification, $form, array('id' => 93)),
            'A missing quotation number must result in a blank merge tag, not a suppressed email'
        );
    }

    /**
     * Test only duplicate-delivery state skips post-SAP dispatch
     */
    public function test_post_sap_notification_skip_reason_does_not_require_a_quote() {
        Functions\when('gform_get_meta')->justReturn('');

        $reflection = new \ReflectionClass($this->plugin);
        $method = $reflection->getMethod('get_sap_processed_notification_skip_reason');
        $method->setAccessible(true);

        $this->assertSame('', $method->invoke($this->plugin, 93));

        Functions\when('gform_get_meta')->justReturn('1');
        $this->assertSame('already sent', $method->invoke($this->plugin, 93));
    }

    /**
     * Test gravity forms active check with simple approach
     */
    public function test_gravity_forms_active_check() {
        // Skip testing private method that tries to load WordPress core files
        // Just verify the method exists and is callable
        $reflection = new \ReflectionClass($this->plugin);
        $this->assertTrue($reflection->hasMethod('is_gravity_forms_active'), 'Method should exist');
        
        $method = $reflection->getMethod('is_gravity_forms_active');
        $this->assertTrue($method->isPrivate(), 'Method should be private');
    }

    /**
     * Test plugin activation
     */
    public function test_plugin_activation() {
        // Mock get_option to return false (no existing settings)
        Functions\when('get_option')
            ->justReturn(false);
        
        // Mock add_option
        Functions\when('add_option')
            ->justReturn(true);
        
        // Mock wp_upload_dir
        Functions\when('wp_upload_dir')
            ->justReturn(array('basedir' => '/tmp/uploads'));
        
        // Mock directory operations
        Functions\when('is_dir')->justReturn(false);
        Functions\when('wp_mkdir_p')->justReturn(true);
        
        // Test activation
        $this->plugin->activate();
        
        $this->assertTrue(true, 'Plugin activation completed without errors');
    }

    /**
     * Test plugin deactivation
     */
    public function test_plugin_deactivation() {
        // Mock get_option for debug logging
        Functions\when('get_option')
            ->justReturn(array('sap_debug' => '0'));
        
        // Mock wp_clear_scheduled_hook
        Functions\when('wp_clear_scheduled_hook')
            ->justReturn(true);
        
        // Test deactivation
        $this->plugin->deactivate();
        
        $this->assertTrue(true, 'Plugin deactivation completed without errors');
    }

    /**
     * Test form settings menu addition
     */
    public function test_add_form_settings_menu() {
        // Mock esc_html__
        Functions\expect('esc_html__')
            ->once()
            ->with('SAP Integration', 'shift8-gravity-forms-sap-b1-integration')
            ->andReturn('SAP Integration');
        
        $existing_menu = array(
            array('name' => 'general', 'label' => 'General'),
            array('name' => 'restrictions', 'label' => 'Restrictions')
        );
        
        $result = $this->plugin->add_form_settings_menu($existing_menu, 123);
        
        $this->assertIsArray($result, 'Should return array');
        $this->assertCount(3, $result, 'Should add one new menu item');
        
        $sap_menu = end($result);
        $this->assertEquals('sap_integration', $sap_menu['name'], 'Should add SAP integration menu');
        $this->assertStringContainsString('SAP Integration', $sap_menu['label'], 'Should have correct label');
    }

    /**
     * Test form settings saving with valid data
     */
    public function test_save_form_settings_valid_data() {
        // Mock rgget and rgpost functions
        Functions\when('rgget')->alias(function($name, $array = null) {
            $data = array('subview' => 'sap_integration');
            return isset($data[$name]) ? $data[$name] : null;
        });
        
        Functions\when('rgpost')->alias(function($name, $array = null) {
            $data = array(
                'gforms_save_form' => 'test_nonce',
                'sap_enabled' => '1',
                'sap_feed_name' => 'Test Feed',
                'sap_card_type' => 'cCustomer',
                'sap_field_mapping' => array(
                    'CardName' => '1',
                    'EmailAddress' => '2',
                    'InvalidField' => '999'
                )
            );
            return isset($data[$name]) ? $data[$name] : null;
        });
        
        // Mock wp_verify_nonce
        Functions\expect('wp_verify_nonce')
            ->once()
            ->with('test_nonce', 'gforms_save_form')
            ->andReturn(true);
        
        // Mock sanitize_text_field
        Functions\expect('sanitize_text_field')
            ->once()
            ->with('Test Feed')
            ->andReturn('Test Feed');
        
        // Mock esc_html__ for field labels
        Functions\when('esc_html__')->alias(function($text) { return $text; });
        
        $form = array('id' => 123);
        
        $result = $this->plugin->save_form_settings($form);
        
        $this->assertArrayHasKey('sap_integration_settings', $result, 'Should add settings to form');
        
        $settings = $result['sap_integration_settings'];
        $this->assertEquals('1', $settings['enabled'], 'Should save enabled setting');
        $this->assertEquals('Test Feed', $settings['feed_name'], 'Should save feed name');
        $this->assertEquals('cCustomer', $settings['card_type'], 'Should save card type');
        $this->assertArrayHasKey('CardName', $settings['field_mapping'], 'Should save valid field mapping');
        $this->assertArrayNotHasKey('InvalidField', $settings['field_mapping'], 'Should filter out invalid fields');
    }

    /**
     * Test form settings saving with test values
     */
    public function test_save_form_settings_with_test_values() {
        // Mock rgget and rgpost functions
        Functions\when('rgget')->alias(function($name, $array = null) {
            $data = array('subview' => 'sap_integration');
            return isset($data[$name]) ? $data[$name] : null;
        });
        
        Functions\when('rgpost')->alias(function($name, $array = null) {
            $data = array(
                'gforms_save_form' => 'test_nonce',
                'sap_enabled' => '1',
                'sap_feed_name' => 'Test Feed',
                'sap_card_type' => 'cCustomer',
                'sap_field_mapping' => array(
                    'CardName' => '1',
                    'EmailAddress' => '2',
                    'GroupCode' => '3'
                ),
                'test_values' => array(
                    'CardName' => 'Test Company Inc',
                    'EmailAddress' => 'test@example.com',
                    'GroupCode' => '102',
                    'InvalidField' => 'should be filtered'
                )
            );
            return isset($data[$name]) ? $data[$name] : null;
        });
        
        // Mock wp_verify_nonce - use when() for flexible mocking
        Functions\when('wp_verify_nonce')->justReturn(true);
        
        // Mock sanitize_text_field - called for feed_name and test_values
        Functions\when('sanitize_text_field')->alias(function($str) { return $str; });
        
        // Mock sanitize_email
        Functions\when('sanitize_email')->alias(function($email) { return $email; });
        
        // Mock esc_html__ for field labels
        Functions\when('esc_html__')->alias(function($text) { return $text; });
        
        $form = array('id' => 123);
        
        $result = $this->plugin->save_form_settings($form);
        
        $this->assertArrayHasKey('sap_integration_settings', $result, 'Should add settings to form');
        
        $settings = $result['sap_integration_settings'];
        $this->assertArrayHasKey('test_values', $settings, 'Should have test_values key');
        $this->assertEquals('Test Company Inc', $settings['test_values']['CardName'], 'Should save CardName test value');
        $this->assertEquals('test@example.com', $settings['test_values']['EmailAddress'], 'Should save EmailAddress test value');
        $this->assertEquals('102', $settings['test_values']['GroupCode'], 'Should save GroupCode test value');
        $this->assertArrayNotHasKey('InvalidField', $settings['test_values'], 'Should filter out invalid test value fields');
    }

    /**
     * Test form settings saving with invalid nonce
     */
    public function test_save_form_settings_invalid_nonce() {
        // Mock rgget
        Functions\when('rgget')->alias(function($name) {
            return $name === 'subview' ? 'sap_integration' : null;
        });
        
        // Mock rgpost for nonce
        Functions\when('rgpost')->alias(function($name) {
            return $name === 'gforms_save_form' ? 'invalid_nonce' : null;
        });
        
        // Mock wp_verify_nonce to return false
        Functions\when('wp_verify_nonce')->justReturn(false);
        
        $form = array('id' => 123);
        $result = $this->plugin->save_form_settings($form);
        
        // Should return form unchanged when nonce is invalid
        $this->assertEquals($form, $result, 'Should not modify form with invalid nonce');
    }

    /**
     * Test form submission processing with disabled integration
     */
    public function test_process_form_submission_disabled() {
        // Mock rgar function
        Functions\when('rgar')->alias(function($array, $key, $default = null) {
            return isset($array[$key]) ? $array[$key] : $default;
        });
        
        $entry = array('1' => 'Test User', '2' => 'test@example.com');
        $form = array(
            'id' => 123,
            'sap_integration_settings' => array('enabled' => '0')
        );
        
        // Should return without processing when disabled (no function calls expected)
        $this->plugin->process_form_submission($entry, $form);
        
        $this->assertTrue(true, 'Should handle disabled integration gracefully');
    }

    /**
     * Test entry to business partner mapping
     */
    public function test_map_entry_to_business_partner() {
        // Mock sanitize_text_field for all field values
        Functions\expect('sanitize_text_field')
            ->times(5)
            ->andReturnUsing(function($input) {
                return $input; // Return as-is for testing
            });
        
        // Mock rgar function
        Functions\when('rgar')->alias(function($array, $key, $default = null) {
            return isset($array[$key]) ? $array[$key] : $default;
        });
        
        $settings = array(
            'card_type' => 'cCustomer',
            'field_mapping' => array(
                'CardName' => '1',
                'EmailAddress' => '2',
                'Phone1' => '3',
                'BPAddresses.Street' => '4',
                'BPAddresses.City' => '5'
            )
        );
        
        $entry = array(
            '1' => 'John Doe',
            '2' => 'john@example.com',
            '3' => '+1-555-123-4567',
            '4' => '123 Main St',
            '5' => 'Anytown'
        );
        
        $form = array('id' => 123);
        
        // Use reflection to test private method
        $reflection = new \ReflectionClass($this->plugin);
        $method = $reflection->getMethod('map_entry_to_business_partner');
        $method->setAccessible(true);
        
        $result = $method->invoke($this->plugin, $settings, $entry, $form);
        
        $this->assertIsArray($result, 'Should return array');
        $this->assertEquals('cCustomer', $result['CardType'], 'Should set correct card type');
        $this->assertEquals('John Doe', $result['CardName'], 'Should map CardName correctly');
        $this->assertEquals('john@example.com', $result['EmailAddress'], 'Should map EmailAddress correctly');
        $this->assertArrayHasKey('BPAddresses', $result, 'Should create BPAddresses array');
        $this->assertEquals('123 Main St', $result['BPAddresses'][0]['Street'], 'Should map address fields correctly');
        $this->assertEquals('bo_BillTo', $result['BPAddresses'][0]['AddressType'], 'Should set correct address type');
    }

    /**
     * Test gravity forms missing notice
     */
    public function test_gravity_forms_missing_notice() {
        // Mock esc_html__
        Functions\when('esc_html__')
            ->justReturn('Shift8 Integration for Gravity Forms and SAP Business One requires Gravity Forms to be installed and activated.');
        
        // Capture output
        ob_start();
        $this->plugin->gravity_forms_missing_notice();
        $output = ob_get_clean();
        
        $this->assertStringContainsString('notice-error', $output, 'Should show error notice');
        $this->assertStringContainsString('Gravity Forms', $output, 'Should mention Gravity Forms');
        $this->assertStringContainsString('requires', $output, 'Should indicate requirement');
    }

    /**
     * Test admin initialization
     */
    public function test_init_admin() {
        // Mock file inclusion - just test it doesn't error
        $this->plugin->init_admin();
        
        $this->assertTrue(true, 'Admin initialization completed without errors');
    }

    /**
     * Test initialization of gravity forms integration
     */
    public function test_init_gravity_forms_integration() {
        // Mock class_exists for GFForms
        Functions\when('class_exists')->justReturn(true);
        
        // Mock add_filter and add_action calls
        Functions\when('add_filter')->justReturn(true);
        Functions\when('add_action')->justReturn(true);
        
        $this->plugin->init_gravity_forms_integration();
        
        $this->assertTrue(true, 'Gravity Forms integration initialization completed');
    }

    /**
     * Test SAP fields helper functions
     */
    public function test_sap_fields_helpers() {
        // Mock esc_html__ for field labels
        Functions\when('esc_html__')->alias(function($text) { return $text; });
        
        // Use reflection to test private methods
        $reflection = new \ReflectionClass($this->plugin);
        
        $get_sap_fields = $reflection->getMethod('get_sap_fields');
        $get_sap_fields->setAccessible(true);
        
        $get_allowed_sap_fields = $reflection->getMethod('get_allowed_sap_fields');
        $get_allowed_sap_fields->setAccessible(true);
        
        $sap_fields = $get_sap_fields->invoke($this->plugin);
        $allowed_fields = $get_allowed_sap_fields->invoke($this->plugin);
        
        // Test that we get expected fields
        $this->assertIsArray($sap_fields, 'get_sap_fields should return array');
        $this->assertArrayHasKey('CardName', $sap_fields, 'Should include CardName field');
        $this->assertArrayHasKey('Phone1', $sap_fields, 'Should include Phone1 field');
        $this->assertArrayHasKey('Phone2', $sap_fields, 'Should include Phone2 field');
        $this->assertArrayHasKey('Cellular', $sap_fields, 'Should include Cellular field');
        $this->assertArrayHasKey('BPAddresses.Country', $sap_fields, 'Should include Country field');
        
        // Test that allowed fields are the keys of sap fields
        $this->assertIsArray($allowed_fields, 'get_allowed_sap_fields should return array');
        $this->assertEquals(array_keys($sap_fields), $allowed_fields, 'Allowed fields should match SAP field keys');
        
        // Test expected count (21 fields total: 11 main + 5 BPAddresses + 5 ContactEmployees)
        // Main fields: CardName, EmailAddress, Phone1, Phone2, Cellular, Fax, Website, GroupCode, Currency, PriceListNum, FreeText
        $this->assertCount(21, $sap_fields, 'Should have 21 SAP fields');
        $this->assertCount(21, $allowed_fields, 'Should have 21 allowed fields');
    }

    /**
     * Test SAP field limits validation - simplified test focusing on the validation logic
     */
    public function test_validate_sap_field_limits() {
        // Mock esc_html__ for field labels and validation messages
        Functions\when('esc_html__')->alias(function($text) { return $text; });
        Functions\when('esc_html')->alias(function($text) { return htmlspecialchars($text); });
        
        // Mock basic Gravity Forms functions
        Functions\when('rgar')->alias(function($array, $key, $default = null) {
            return isset($array[$key]) ? $array[$key] : $default;
        });
        
        // Test with disabled SAP integration - should pass through unchanged
        $form_disabled = array(
            'id' => 123,
            'sap_integration_settings' => array(
                'enabled' => '0'  // Disabled
            )
        );
        
        $validation_result_disabled = array(
            'is_valid' => true,
            'form' => $form_disabled
        );
        
        $result_disabled = $this->plugin->validate_sap_field_limits($validation_result_disabled);
        $this->assertTrue($result_disabled['is_valid'], 'Should pass validation when SAP integration is disabled');
        
        // Test with no field mapping - should pass through unchanged
        $form_no_mapping = array(
            'id' => 123,
            'sap_integration_settings' => array(
                'enabled' => '1',
                'field_mapping' => array() // No mappings
            )
        );
        
        $validation_result_no_mapping = array(
            'is_valid' => true,
            'form' => $form_no_mapping
        );
        
        $result_no_mapping = $this->plugin->validate_sap_field_limits($validation_result_no_mapping);
        $this->assertTrue($result_no_mapping['is_valid'], 'Should pass validation when no field mapping exists');
    }
    
    /**
     * Test SAP field limits helper function
     */
    public function test_get_sap_field_limits() {
        // Use reflection to test private method
        $reflection = new \ReflectionClass($this->plugin);
        $method = $reflection->getMethod('get_sap_field_limits');
        $method->setAccessible(true);
        
        $limits = $method->invoke($this->plugin);
        
        $this->assertIsArray($limits, 'Should return array of field limits');
        $this->assertArrayHasKey('CardName', $limits, 'Should include CardName limits');
        $this->assertArrayHasKey('BPAddresses.State', $limits, 'Should include State limits');
        
        // Test specific field limits
        $this->assertEquals(100, $limits['CardName']['max_length'], 'CardName should have 100 char limit');
        $this->assertEquals(3, $limits['BPAddresses.State']['max_length'], 'State should have 3 char limit');
        $this->assertFalse($limits['CardName']['required'], 'CardName should not be required');
        $this->assertFalse($limits['BPAddresses.State']['required'], 'State should not be required');
        
        // Test validation messages for special fields
        $this->assertArrayHasKey('validation_message', $limits['BPAddresses.State'], 'State should have validation message');
        $this->assertArrayHasKey('validation_message', $limits['BPAddresses.Country'], 'Country should have validation message');
    }
} 