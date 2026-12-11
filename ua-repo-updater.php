<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
if ( ! class_exists( 'UA_Repo_Updater' ) ) {
    class UA_Repo_Updater {
        private $file; private $repo; private $slug; private $version; private $asset; private $name; private $cache_key;
        public function __construct( $file, $repo, $slug, $version, $asset, $name ) {
            $this->file=$file; $this->repo=$repo; $this->slug=$slug; $this->version=$version; $this->asset=$asset; $this->name=$name;
            $this->cache_key='ua_repo_release_'.md5($repo);
            add_filter('update_plugins_github.com',array($this,'native_update'),10,4);
            add_filter('pre_set_site_transient_update_plugins',array($this,'check_update'));
            add_filter('plugins_api',array($this,'plugin_info'),20,3);
            add_filter('upgrader_source_selection',array($this,'fix_directory'),10,4);
            add_action('upgrader_process_complete',array($this,'clear_cache'),10,2);
        }
        private function release() {
            $cached=get_site_transient($this->cache_key);
            if(is_array($cached)&&!empty($cached['tag_name'])) return $cached;
            $response=wp_remote_get('https://api.github.com/repos/'.$this->repo.'/releases/latest',array('timeout'=>12,'redirection'=>3,'headers'=>array('Accept'=>'application/vnd.github+json','User-Agent'=>'UA-Repo-Updater/'.$this->slug)));
            $data=false;
            if(!is_wp_error($response)&&200===(int)wp_remote_retrieve_response_code($response)){
                $json=json_decode(wp_remote_retrieve_body($response),true);
                if(is_array($json)&&!empty($json['tag_name'])&&empty($json['draft'])&&empty($json['prerelease'])) $data=$json;
            }
            if(!is_array($data)){
                $page=wp_remote_get('https://github.com/'.$this->repo.'/releases/latest',array('timeout'=>12,'redirection'=>5,'headers'=>array('Accept'=>'text/html','User-Agent'=>'UA-Repo-Updater/'.$this->slug)));
                if(!is_wp_error($page)&&200===(int)wp_remote_retrieve_response_code($page)){
                    $body=(string)wp_remote_retrieve_body($page);
                    if(preg_match('~/'.preg_quote($this->repo,'~').'/releases/tag/([^"?#/<>]+)~i',$body,$m)){
                        $tag=rawurldecode(html_entity_decode($m[1],ENT_QUOTES,'UTF-8')); $v=ltrim($tag,'vV');
                        if(preg_match('/^\d+(?:\.\d+){1,3}(?:[-+][A-Za-z0-9.-]+)?$/',$v)){
                            $data=array('tag_name'=>$tag,'html_url'=>'https://github.com/'.$this->repo.'/releases/tag/'.rawurlencode($tag),'zipball_url'=>'https://github.com/'.$this->repo.'/archive/refs/tags/'.rawurlencode($tag).'.zip','assets'=>array(array('name'=>$this->asset,'browser_download_url'=>'https://github.com/'.$this->repo.'/releases/download/'.rawurlencode($tag).'/'.rawurlencode($this->asset))),'body'=>'');
                        }
                    }
                }
            }
            if(!is_array($data)||empty($data['tag_name'])){set_site_transient($this->cache_key,'error',5*MINUTE_IN_SECONDS);return false;}
            set_site_transient($this->cache_key,$data,15*MINUTE_IN_SECONDS); return $data;
        }
        private function version_from_release($release){$v=ltrim(sanitize_text_field($release['tag_name']??''),'vV');return preg_match('/^\d+(?:\.\d+){1,3}(?:[-+][A-Za-z0-9.-]+)?$/',$v)?$v:'';}
        private function package($release){
            foreach((array)($release['assets']??array()) as $asset){if(!empty($asset['name'])&&$asset['name']===$this->asset&&!empty($asset['browser_download_url']))return esc_url_raw($asset['browser_download_url']);}
            return !empty($release['zipball_url'])?esc_url_raw($release['zipball_url']):'';
        }
        private function update_object($plugin,$release,$version){
            $package=$this->package($release); if(!$package)return false;
            return (object)array('id'=>'https://github.com/'.$this->repo,'slug'=>$this->slug,'plugin'=>$plugin,'version'=>$version,'new_version'=>$version,'url'=>!empty($release['html_url'])?esc_url_raw($release['html_url']):'https://github.com/'.$this->repo.'/releases/latest','package'=>$package,'requires'=>'6.0','requires_php'=>'7.4','tested'=>'');
        }
        public function native_update($update,$plugin_data,$plugin_file,$locales=array()){
            if($plugin_file!==plugin_basename($this->file))return $update;
            $uri=(string)($plugin_data['UpdateURI']??'');
            if(strtolower((string)wp_parse_url($uri,PHP_URL_HOST))!=='github.com'||strcasecmp(trim((string)wp_parse_url($uri,PHP_URL_PATH),'/'),$this->repo)!==0)return $update;
            $release=$this->release(); if(!$release)return $update; $v=$this->version_from_release($release);
            $local=!empty($plugin_data['Version'])?sanitize_text_field($plugin_data['Version']):$this->version;
            if(!$v||!version_compare($v,$local,'>'))return false;
            return $this->update_object($plugin_file,$release,$v)?:$update;
        }
        public function check_update($transient){
            if(!is_object($transient)||empty($transient->checked))return $transient;
            $plugin=plugin_basename($this->file); if(!isset($transient->checked[$plugin]))return $transient;
            $release=$this->release(); if(!$release)return $transient; $v=$this->version_from_release($release);
            $plugin_data=get_file_data($this->file,array('Version'=>'Version'),'plugin');$local_version=!empty($plugin_data['Version'])?$plugin_data['Version']:$this->version;
            if($v&&version_compare($v,$local_version,'>')){$item=$this->update_object($plugin,$release,$v);if($item)$transient->response[$plugin]=$item;}
            return $transient;
        }
        public function plugin_info($result,$action,$args){
            if('plugin_information'!==$action||empty($args->slug)||$args->slug!==$this->slug)return $result;
            $release=$this->release();if(!$release)return $result;$v=$this->version_from_release($release);
            return (object)array('name'=>$this->name,'slug'=>$this->slug,'version'=>$v?:$this->version,'author'=>'<a href="https://uaserver.pp.ua/">UAServer</a>','homepage'=>'https://github.com/'.$this->repo,'download_link'=>$this->package($release),'requires'=>'6.0','requires_php'=>'7.4','sections'=>array('description'=>esc_html($this->name),'changelog'=>wp_kses_post(wpautop(make_clickable((string)($release['body']??''))))));
        }
        public function fix_directory($source,$remote_source,$upgrader,$hook_extra){
            if(is_wp_error($source)||empty($hook_extra['plugin'])||$hook_extra['plugin']!==plugin_basename($this->file))return $source;
            $target=trailingslashit($remote_source).$this->slug;if(untrailingslashit($source)===untrailingslashit($target))return $source;
            global $wp_filesystem;if(!$wp_filesystem){require_once ABSPATH.'wp-admin/includes/file.php';WP_Filesystem();global $wp_filesystem;}
            if(!$wp_filesystem||$wp_filesystem->exists($target))return new WP_Error('ua_repo_update_directory','Could not prepare the plugin update directory.');
            if(!$wp_filesystem->move($source,$target,true))return new WP_Error('ua_repo_update_move','Could not prepare the plugin update package.');
            return trailingslashit($target);
        }
        public function clear_cache($upgrader,$options){
            if(($options['action']??'')!=='update'||($options['type']??'')!=='plugin')return;
            $plugins=is_array($options['plugins']??null)?$options['plugins']:array();
            if(in_array(plugin_basename($this->file),$plugins,true)){delete_site_transient($this->cache_key);delete_site_transient('update_plugins');}
        }
    }
}
