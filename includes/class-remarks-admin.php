<?php
if (!defined('ABSPATH')) exit;
class SRL_Remarks_Admin {
    const ITEMS = ["Class Teacher's Remark", "Principal's Remarks"];
    const HEAD = ['userid','grade_item_id','item_name','original','corrected'];
    public static function init() {
        add_action('admin_menu', function(){ add_submenu_page('srl-results','Remarks Manager','Remarks Manager','manage_options','srl-remarks',[__CLASS__,'page']); }, 20);
        add_action('admin_post_srl_remarks_export',[__CLASS__,'export']);
    }
    private static function api($fn,$params) {
        if (!srl_moodle_token()) throw new RuntimeException('Moodle token missing.');
        $r=wp_remote_post(srl_moodle_endpoint(),['timeout'=>60,'body'=>array_merge($params,['wstoken'=>srl_moodle_token(),'wsfunction'=>$fn,'moodlewsrestformat'=>'json'])]);
        if(is_wp_error($r)||wp_remote_retrieve_response_code($r)!==200) throw new RuntimeException('Moodle request failed.');
        $d=json_decode(wp_remote_retrieve_body($r),true);
        if(!is_array($d)||isset($d['exception'])||isset($d['errorcode'])) throw new RuntimeException('Moodle rejected the request. Check service permissions.');
        return $d;
    }
    private static function courses(){
        $e=srl_moodle_endpoint(); $t=srl_moodle_token();
        $all=self::api('core_course_get_courses',[]); $out=[];
        foreach([4=>'UGH',13=>'OKO'] as $root=>$label){
            if(srl_campus_root() && srl_campus_root()!==$root) continue;
            $cats=SRL_Moodle_API::fetch_campus_categories($e,$t,$root);
            if(!is_array($cats)) throw new RuntimeException('Cannot verify campus categories.');
            foreach($all as $c) if(isset($c['id'],$c['categoryid']) && in_array((int)$c['categoryid'],$cats,true)) $out[(int)$c['id']]=$label.' — '.$c['fullname'];
        }
        asort($out); return $out;
    }
    private static function rows($id){
        if(!isset(self::courses()[$id])) throw new RuntimeException('Course not allowed.');
        $d=self::api('gradereport_user_get_grade_items',['courseid'=>$id]);
        if(!isset($d['usergrades'])) throw new RuntimeException('Missing grade data.');
        $rows=[];
        foreach($d['usergrades'] as $u) foreach($u['gradeitems']??[] as $i){
            if(!in_array($i['itemname']??'',self::ITEMS,true)) continue;
            $raw=(string)($i['feedback']??'');
            $text=trim(html_entity_decode(wp_strip_all_tags(preg_replace('~<br\s*/?>|</p>~i',"\n",$raw)),ENT_QUOTES|ENT_HTML5,'UTF-8'));
            if($text==='') continue;
            $key=(int)$u['userid'].':'.(int)$i['id'];
            $rows[$key]=['userid'=>(int)$u['userid'],'grade_item_id'=>(int)$i['id'],'item_name'=>$i['itemname'],'original'=>$text,'corrected'=>$text,'name'=>$u['userfullname']??'','hash'=>hash('sha256',$raw)];
        } return $rows;
    }
    private static function guard(){if(!current_user_can('manage_options')) wp_die('Not authorised.'); check_admin_referer('srl_remarks');}
    private static function sign($id,$key,$row){return hash_hmac('sha256',get_current_blog_id().'|'.$id.'|'.$key.'|'.$row['hash'],wp_salt('nonce'));}
    public static function export(){
        self::guard(); $id=absint($_POST['courseid']??0);
        try{$rows=self::rows($id);}catch(Throwable $e){wp_die(esc_html($e->getMessage()));}
        nocache_headers(); header('Content-Type: text/csv; charset=UTF-8'); header('Content-Disposition: attachment; filename="course_'.$id.'_remarks.csv"');
        $f=fopen('php://output','w'); fwrite($f,"\xEF\xBB\xBF"); fputcsv($f,array_merge(self::HEAD,['signature']));
        foreach($rows as $key=>$r){$v=[];foreach(self::HEAD as $h){$s=(string)$r[$h];$v[]=preg_match('/^[\s]*[=+@-]/u',$s)?"'".$s:$s;} $v[]=self::sign($id,$key,$r);fputcsv($f,$v);} fclose($f);exit;
    }
    public static function page(){
        if(!current_user_can('manage_options')) return;
        echo '<div class="wrap"><h1>Remarks Manager</h1><p>Export, correct, review and save teacher and principal remarks. No grades are changed.</p>';
        try{
            $courses=self::courses(); $id=absint($_POST['courseid']??0); $mode=sanitize_key($_POST['mode']??'');
            echo '<form method="post">';wp_nonce_field('srl_remarks');echo '<select name="courseid" required><option value="">Select course (campus / class / term / session)</option>';
            foreach($courses as $k=>$label) echo '<option value="'.esc_attr($k).'" '.selected($id,$k,false).'>'.esc_html($label).'</option>';
            echo '</select> <button class="button button-primary" name="mode" value="load">Load remarks</button></form>';
            if(!$id) {echo '</div>';return;} self::guard(); $rows=self::rows($id);
            if($mode==='save'){
                $approved=(array)($_POST['approve']??[]); $edits=(array)($_POST['corrected']??[]); $sigs=(array)($_POST['signature']??[]);
                foreach($approved as $key=>$yes){
                    if(!isset($rows[$key],$edits[$key],$sigs[$key])||!is_string($edits[$key])||!is_string($sigs[$key])||!hash_equals(self::sign($id,$key,$rows[$key]),$sigs[$key])){echo '<p>Skipped stale or invalid remark.</p>';continue;}
                    $r=$rows[$key]; $new=trim(sanitize_textarea_field(wp_unslash($edits[$key]))); if($new===''||$new===$r['original']) continue;
                    try{$res=self::api('local_remarkupdater_update_feedback',['courseid'=>$id,'userid'=>$r['userid'],'gradeitemid'=>$r['grade_item_id'],'feedback'=>$new]); if(($res['success']??true)===false) throw new RuntimeException('Update rejected.'); echo '<p>'.esc_html($r['name'].' — '.$r['item_name'].': request accepted; verify below.').'</p>'; }catch(Throwable $e){echo '<p>'.esc_html($r['name'].' — update failed: '.$e->getMessage()).'</p>';}
                } $rows=self::rows($id);
            }
            if($mode==='import'){
                $file=$_FILES['csv']??[]; if(($file['error']??1)!==UPLOAD_ERR_OK||($file['size']??0)>2000000||!is_uploaded_file($file['tmp_name'])) throw new RuntimeException('Invalid CSV upload (maximum 2 MB).');
                $f=fopen($file['tmp_name'],'r'); $head=fgetcsv($f); if(!$head) throw new RuntimeException('Empty CSV.'); $head[0]=preg_replace('/^\xEF\xBB\xBF/','',$head[0]);
                if(array_diff(array_merge(self::HEAD,['signature']),$head)||count(array_unique($head))!==count($head)) throw new RuntimeException('CSV columns missing or duplicated.');
                $seen=[]; while(($v=fgetcsv($f))!==false){if(count($v)!==count($head))continue;$r=array_combine($head,$v);$key=$r['userid'].':'.$r['grade_item_id'];if(isset($seen[$key]))throw new RuntimeException('Duplicate CSV row.');$seen[$key]=true;
                    if(!isset($rows[$key])||!hash_equals(self::sign($id,$key,$rows[$key]),$r['signature'])){echo '<p>Skipped stale or invalid CSV row.</p>';continue;} $rows[$key]['corrected']=trim($r['corrected']);
                } fclose($f);
            }
            echo '<p>'.count($rows).' non-empty remarks.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('srl_remarks');echo '<input type="hidden" name="action" value="srl_remarks_export"><input type="hidden" name="courseid" value="'.$id.'"><button class="button">Export CSV (without student names)</button></form>';
            echo '<form method="post" enctype="multipart/form-data" style="margin:15px 0">';wp_nonce_field('srl_remarks');echo '<input type="hidden" name="courseid" value="'.$id.'"><input type="file" name="csv" accept=".csv" required><button class="button" name="mode" value="import">Import corrected CSV</button></form>';
            echo '<form method="post">';wp_nonce_field('srl_remarks');echo '<input type="hidden" name="courseid" value="'.$id.'"><table class="widefat striped"><thead><tr><th>Student / remark</th><th>Original</th><th>Corrected</th><th>Approve</th></tr></thead><tbody>';
            foreach($rows as $key=>$r){$k=esc_attr($key);echo '<tr><td>'.esc_html($r['name'].' — '.$r['item_name']).'</td><td>'.esc_html($r['original']).'</td><td><textarea style="width:100%" rows="3" name="corrected['.$k.']">'.esc_textarea($r['corrected']).'</textarea><input type="hidden" name="signature['.$k.']" value="'.esc_attr(self::sign($id,$key,$r)).'"></td><td><input type="checkbox" name="approve['.$k.']" value="1" aria-label="Approve remark"></td></tr>';}
            echo '</tbody></table><p><button class="button button-primary" name="mode" value="save">Save approved corrections</button></p></form>';
        }catch(Throwable $e){echo '<div class="notice notice-error"><p>'.esc_html($e->getMessage()).'</p></div>';} echo '</div>';
    }
}
SRL_Remarks_Admin::init();
