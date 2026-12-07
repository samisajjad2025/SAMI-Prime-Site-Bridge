<?php
/**
 * Plugin Name: SAMI WP Controller — MCP Connector (Staging)
 * Description: OAuth MCP adapter for the existing SAMI WP Controller. Staging-only prototype, approval-gated proposals.
 * Version: 0.1.0
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Requires Plugins: mcp-adapter
 * Author: SAMI PRIME RESEARCH
 * License: GPL-2.0-or-later
 */
if (!defined('ABSPATH')) exit;
final class SAMI_WPC_MCP_010 {
 const ENABLE='sami_wpc_mcp_staging_enabled';
 const CAP='sami_wpc_propose';
 const NAMES=['sami-controller/health','sami-controller/pages','sami-controller/inspect','sami-controller/propose'];
 public static function enabled() {
  return function_exists('wp_get_environment_type') && in_array(wp_get_environment_type(),['staging','development','local'],true) && get_option(self::ENABLE,'0')==='1' && class_exists('SAMI_WPC_100') && get_option('sami_wpc_enabled','0')==='1' && is_readable(__DIR__.'/vendor/autoload.php');
 }
 public static function permission($input=null) {
  return self::enabled() && is_user_logged_in() && current_user_can(self::CAP) && !current_user_can('manage_options') && SAMI_WPC_100::permission()===true ? true : new WP_Error('sami_mcp_forbidden','Use the dedicated controller agent on an explicitly enabled staging site.');
 }
 public static function boot() {
  add_action('admin_menu', function(){ add_management_page('SAMI MCP Staging','SAMI MCP Staging','manage_options','sami-mcp-staging',[__CLASS__,'admin']); });
  add_action('admin_post_sami_mcp_stage_save',[__CLASS__,'save']);
  add_action('plugins_loaded',[__CLASS__,'load'],1);
 }
 public static function load() {
  if(!self::enabled()) return;
  require_once __DIR__.'/vendor/autoload.php';
  add_filter('wpmedia_mcp_oauth_trusted_publishers',function($publishers){
   $ids=['https://chatgpt.com/oauth/client.json'];
   if(defined('SAMI_MCP_CHATGPT_CLIENT_ID') && is_string(SAMI_MCP_CHATGPT_CLIENT_ID) && preg_match('~^https://chatgpt\.com/oauth/[A-Za-z0-9_-]+/client\.json$~D',SAMI_MCP_CHATGPT_CLIENT_ID)) $ids[]=SAMI_MCP_CHATGPT_CLIENT_ID;
   return ['chatgpt'=>['client_ids'=>$ids,'host'=>'chatgpt.com']];
  });
  add_filter('wpmedia_mcp_oauth_server_enabled',function($enabled){return self::enabled() && $enabled;},PHP_INT_MAX);
  // Isolate staging MCP abilities; never allow arbitrary registered abilities through this test connector.
  add_filter('wp_register_ability_args',function($args,$name){
   if(!in_array($name,self::NAMES,true)){
    if(!isset($args['meta']) || !is_array($args['meta'])) $args['meta']=[];
    if(!isset($args['meta']['mcp']) || !is_array($args['meta']['mcp'])) $args['meta']['mcp']=[];
    $args['meta']['mcp']['public']=false;
   }
   return $args;
  },PHP_INT_MAX,2);
  add_filter('mcp_adapter_create_default_server','__return_false',PHP_INT_MAX);
  foreach(['discover_abilities','get_ability_info','execute_ability'] as $key) add_filter('mcp_adapter_'.$key.'_capability',function(){return self::CAP;},PHP_INT_MAX);
  add_action('wp_abilities_api_categories_init',function(){wp_register_ability_category('sami-controller',['label'=>'SAMI Controller','description'=>'Approval-gated staging tests']);});
  add_action('wp_abilities_api_init',[__CLASS__,'abilities']);
  if(class_exists('WPMedia\\MCP\\OAuth\\Bootstrap')) \WPMedia\MCP\OAuth\Bootstrap::instance();
 }
 public static function admin() {
  if(!current_user_can('manage_options')) return;
  echo '<div class="wrap"><h1>SAMI MCP Staging</h1><p>Production is always blocked. Requires the existing controller, official MCP Adapter, bundled OAuth library and a staging environment.</p><p>Environment: '.esc_html(wp_get_environment_type()).'</p><p>Connector active: '.(self::enabled()?'yes':'no').'</p><p>Use the dedicated non-admin agent for OAuth. All change proposals require separate administrator approval in SAMI WP Controller.</p><p>Server: <code>'.esc_html(rest_url('mcp/mcp-oauth-server')).'</code></p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="sami_mcp_stage_save">';
  wp_nonce_field('sami_mcp_stage_save'); echo '<label><input type="checkbox" name="enabled" value="1" '.checked(get_option(self::ENABLE,'0'),'1',false).'> Enable staging MCP</label>'; submit_button('Save'); echo '</form></div>';
 }
 public static function save() {
  if(!current_user_can('manage_options')) wp_die('Forbidden',403);
  check_admin_referer('sami_mcp_stage_save');
  update_option(self::ENABLE,isset($_POST['enabled']) && in_array(wp_get_environment_type(),['staging','development','local'],true)?'1':'0',false);
  if(class_exists('WPMedia\\MCP\\OAuth\\Bootstrap')) \WPMedia\MCP\OAuth\Bootstrap::schedule_rewrite_flush();
  wp_safe_redirect(admin_url('tools.php?page=sami-mcp-staging')); exit;
 }
 private static function schema($properties=[],$required=[]) { $s=['type'=>'object','properties'=>$properties?:new stdClass(),'additionalProperties'=>false]; if($required)$s['required']=$required; return $s; }
 public static function abilities() {
  $string=['type'=>'string']; $id=['type'=>'integer','minimum'=>1];
  $defs=[
   'health'=>['Controller health','Read-only health check.',self::schema(),'health',true],
   'pages'=>['Find published pages','Search published public WordPress pages and posts on staging.',self::schema(['search'=>$string,'page'=>$id]),'pages',true],
   'inspect'=>['Inspect page','Read supported Elementor widget fields and hashes from one staging page.',self::schema(['id'=>$id],['id']),'inspect',true],
   'propose'=>['Submit change proposal','Create a pending proposal only. Does not publish. Requires explicit user instruction and WordPress administrator approval.',self::schema(['page_id'=>$id,'widget_id'=>$string,'field'=>$string,'expected_sha256'=>['type'=>'string','pattern'=>'^[a-f0-9]{64}$'],'value'=>['type'=>'string','maxLength'=>100000]],['page_id','widget_id','field','expected_sha256','value']),'propose',false]
  ];
  foreach($defs as $key=>$d) wp_register_ability('sami-controller/'.$key,[
   'label'=>$d[0],'description'=>$d[1],'category'=>'sami-controller','input_schema'=>$d[2],
   'permission_callback'=>[__CLASS__,'permission'],
   'execute_callback'=>function($input=[])use($d){
    $p=self::permission(); if($p!==true)return $p;
    $data=is_array($input)?$input:[]; $r=new WP_REST_Request($d[3]==='propose'?'POST':'GET');
    if($d[3]==='propose'){ $r->set_header('content-type','application/json');$r->set_body(wp_json_encode($data)); }
    else foreach($data as $k=>$v)$r->set_param($k,$v);
    $result=call_user_func(['SAMI_WPC_100',$d[3]],$r);
    return $result instanceof WP_REST_Response?$result->get_data():$result;
   },
   'meta'=>['public'=>false,'show_in_rest'=>false,'mcp'=>['public'=>true,'type'=>'tool'],'annotations'=>['readonly'=>$d[4],'destructive'=>false,'idempotent'=>$d[4]]]
  ]);
 }
}
SAMI_WPC_MCP_010::boot();
register_activation_hook(__FILE__,function(){update_option(SAMI_WPC_MCP_010::ENABLE,'0',false);});
register_deactivation_hook(__FILE__,function(){update_option(SAMI_WPC_MCP_010::ENABLE,'0',false);});
