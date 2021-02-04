<?php

namespace WML\Classes;

class DbTable
{


    public static function wml_plugin_activated()
    {
        $wml_db_version = "0.3";
        if (get_option('wml_db_version') !== $wml_db_version) {
            self::create_db_table();
        }
        // self::create_db_table();
    }

    /**
     * Create database table when the Plugin is installed for the first time
     * @global object $wpdb
     * @global string $table_name
     */

    public static function create_db_table()
    {
        die("dffd");
        global $wpdb;
        $table_name = $wpdb->prefix . 'wml_entries';

        $wpdb_collate = $wpdb->collate;
        $query = $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table_name));
        if ($wpdb->get_var($query) != $table_name) {
            $sql = "CREATE TABLE  {$table_name}  (
			`id` int(11) PRIMARY KEY AUTO_INCREMENT NOT NULL,
			`to_email` varchar(100) NOT NULL,
			`subject` varchar(250) NOT NULL,
			`message` text NOT NULL,
			`headers` text NOT NULL,
			`attachments` text NOT NULL,
			`sent_date` varchar(50) NOT NULL,
			`captured_gmt` varchar(50) NOT NULL
		  )collate {$wpdb_collate};";
            //echo $sql;
            require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
            dbDelta($sql, true);
            // add_option("wp-email-log-db", WML_VERSION);

        }
        if ($wpdb->get_var("SHOW TABLES LIKE '" . $table_name . "'")) {
            update_option('wml_db_version', WML_VERSION);
        }
        //        $query = $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table_name ) );
        //        if ( $wpdb->get_var( $query ) == $table_name ) {
        //            echo "Table Created";
        //        }

    }
}
