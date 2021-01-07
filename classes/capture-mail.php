<?php
namespace WML\Classes;

class Capture_Mail{
    /**
     * Log all email to database
     *
     * @global object $wpdb
     * @param array $mail_info Information about email
     * @return array Information about email
     */
    function log_email($mail_info) {
        echo '<pre>'; print_r($mail_info); echo '</pre>';
        echo current_time('timestamp');
        die('dfdsa');
        global $wpdb;
        $table_name = $wpdb->prefix . 'wml_entries';
        $attachment_present = (count ($mail_info['attachments']) > 0) ? "true" : "false";

        // Log into the database
        $wpdb->insert($table_name, array(
            'to_email' => $mail_info['to'],
            'subject' => $mail_info['subject'],
            'message' => $mail_info['message'],
            'headers' => $mail_info['headers'],
            'attachments' => $attachment_present,
            'sent_date' =>  current_time('timestamp'),
        ));

        // return unmodifiyed array
        return $mail_info;
    }
}