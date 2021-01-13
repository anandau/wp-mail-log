<?php

namespace WML\Classes;


use WP_REST_Controller;
use WP_REST_Server;
use WP_Query;
use WP_REST_Request;
use WP_Error;
use WP_REST_Response;

class API extends WP_REST_Controller
{

    protected $namespace = 'wml/v1';
    /**
     * Constructor.
     */
    public function __construct()
    {
    }

    public function register_routes()
    {
        register_rest_route(
            $this->namespace,
            '/wml_logs',
            // Get Log -> done
            [
                [
                    'methods'             => WP_REST_Server::CREATABLE,
                    'callback'            => [$this, 'view_log'],
                    'permission_callback' => [$this, 'check_permission'],
                ],
            ]
        );
    }

    private function get_params($request)
    {
        return $request->get_json_params();
    }
    private function make_params()
    {
    }

    public function view_log(WP_REST_Request $request)
    {

        global $wpdb;
        $params = $this->get_params($request);
        if ($params['pageIndex'] >= 1) {
            $limit = ' limit ' . $params['pageSize'] * $params['pageIndex'] . ',' . $params['pageSize'];
        } else {
            $limit = ' limit ' . $params['pageSize'];
        }


        $table_name = $wpdb->prefix . 'wml_entries';
        if (!empty($params['endDate']) && !empty($params['startDate'])) {
            $query = "SELECT * FROM " . $table_name . " WHERE sent_date BETWEEN " . $params['startDate'] . " AND " . $params['startDate'];
        } else {
            $query = "SELECT * FROM " . $table_name . $limit;
        }
        $sql = $wpdb->get_results($query);

        $cols = [];
        foreach ($wpdb->get_col("DESC " . $table_name, 0) as $column_name) {
            $cols[] = $column_name;
        }
        $entry_count_query = "SELECT count(id) from " . $table_name;
        //return $entry_count_query;
        $entry_result = $wpdb->get_var($entry_count_query);
        $res = [
            'columns'   => $cols,
            'data' => $sql,
            'totalRows' => $entry_result
        ];
        return rest_ensure_response($res);
    }

    // global $wpdb;
    // $table_name = $wpdb->prefix . 'wml_entries';
    // $sql = "(SELECT * FROM" . $table_name . ")";
    // require_once(ABSPATH . 'wp-admin/includes/upgrade.php');
    // $logs = ;
    // return wp_send_json($sql);
    //return rest_ensure_response('This is private data.');


    public function check_permission()
    {
        // Restrict endpoint to only users who have the edit_posts capability.
        if (!current_user_can('edit_posts')) {
            return new WP_Error('rest_forbidden', esc_html__('OMG you can not view private data.', 'my-text-domain'), array('status' => 401));
        }

        // This is a black-listing approach. You could alternatively do this via white-listing, by returning false here and changing the permissions check.
        return true;
    }
}
