<?php
if (!defined('ABSPATH')) exit;
class SRL_Remarks_Admin {
    const ITEMS = ["Class Teacher's Remark", "Principal's Remarks"];
    const HEAD = ['userid','grade_item_id','item_name','original','corrected'];
    public static function init() {
        add_action('admin_menu', function(){ add_submenu_page('srl-results','Remarks Manager','Remarks Manager','manage_options','srl-remarks',[__CLASS__,'page']); }, 20);
        add_action('admin_post_srl_remarks_export',[__CLASS__,'export']);
        add_action('wp_ajax_srl_remarks_batch',[__CLASS__,'batch']);
    }
    private static function api($fn,$params) {
        if (!srl_moodle_token()) throw new RuntimeException('Moodle token missing.');
        $r=wp_remote_post(srl_moodle_endpoint(),['timeout'=>60,'body'=>array_merge($params,['wstoken'=>srl_moodle_token(),'wsfunction'=>$fn,'moodlewsrestformat'=>'json'])]);
        if(is_wp_error($r)) throw new RuntimeException('Moodle transport error: '.self::safe_error($r->get_error_message()));
        $status=wp_remote_retrieve_response_code($r);
        $d=json_decode(wp_remote_retrieve_body($r),true);
        if(is_array($d) && (isset($d['exception'])||isset($d['errorcode']))) throw new RuntimeException('Moodle: '.self::safe_error(($d['errorcode']??$d['exception']??'error').': '.($d['message']??'Request rejected')));
        if($status!==200) throw new RuntimeException('Moodle HTTP '.$status);
        if(!is_array($d)) throw new RuntimeException('Invalid Moodle JSON response.');
        return $d;
    }
    private static function safe_error($message){
        $message=(string)$message; $token=srl_moodle_token();
        if($token) $message=str_replace([$token,rawurlencode($token)],'[redacted]',$message);
        $message=preg_replace('~(https?://)[^\s<>]+~i','$1[redacted]',$message);
        $message=preg_replace('~(wstoken|token|password|authorization)\s*[=:]\s*[^\s&,;]+~i','$1=[redacted]',$message);
        return substr(sanitize_text_field($message),0,500);
    }
    private static function cachekey($suffix){return "srl_rm_".md5(srl_moodle_endpoint()."|".srl_moodle_token()."|".get_current_blog_id()."|".$suffix);}
    private static function courses(){
        $key=self::cachekey("courses"); $cached=get_transient($key); if(is_array($cached)) return $cached;
        $e=srl_moodle_endpoint(); $t=srl_moodle_token();
        $all=self::api('core_course_get_courses',[]); $out=[];
        foreach([4=>'UGH',13=>'OKO'] as $root=>$label){
            if(srl_campus_root() && srl_campus_root()!==$root) continue;
            $cats=SRL_Moodle_API::fetch_campus_categories($e,$t,$root);
            if(!is_array($cats)) throw new RuntimeException('Cannot verify campus categories.');
            foreach($all as $c) if(isset($c['id'],$c['categoryid']) && in_array((int)$c['categoryid'],$cats,true)) $out[(int)$c['id']]=$label.' — '.$c['fullname'];
        }
        asort($out); set_transient($key,$out,7*DAY_IN_SECONDS); return $out;
    }
    private static function remark_type($name){
        $name=strtolower(trim(str_replace(["’","‘","'"], '', (string)$name)));
        $name=preg_replace('/\s+/u',' ',$name);
        if(preg_match('/^(?:class )?teachers? remarks?$/',$name)) return 'teacher';
        if(preg_match('/^principals? remarks?$/',$name)) return 'principal';
        return '';
    }
    private static function rows($id,$fresh=false,&$stats=null){
        if(!isset(self::courses()[$id])) throw new RuntimeException('Course not allowed.');
        $key=self::cachekey('report_'.$id); $d=$fresh?false:get_transient($key); if(!is_array($d)){ $d=self::api('gradereport_user_get_grade_items',['courseid'=>$id]); if(isset($d['usergrades'])) set_transient($key,$d,15*MINUTE_IN_SECONDS); }
        if(!isset($d['usergrades'])) throw new RuntimeException('Missing grade data.');
        $rows=[]; $stats=['teacher'=>0,'principal'=>0,'empty_teacher'=>0,'empty_principal'=>0,'items'=>[]];
        foreach($d['usergrades'] as $u) foreach($u['gradeitems']??[] as $i){
             $name=(string)($i['itemname']??''); if($name!=='') $stats['items'][$name]=true;
            $type=self::remark_type($name); if(!$type) continue;
            $raw=(string)($i['feedback']??'');
            $text=trim(html_entity_decode(wp_strip_all_tags(preg_replace('~<br\s*/?>|</p>~i',"\n",$raw)),ENT_QUOTES|ENT_HTML5,'UTF-8'));
            if($text===''){ $stats['empty_'.$type]++; continue; } $stats[$type]++;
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
    private static function jobkey($job){return self::cachekey('job_'.get_current_user_id().'_'.$job);}
    public static function batch(){
        if(!current_user_can('manage_options')) wp_send_json_error('Not authorised.',403);
        check_ajax_referer('srl_remarks_batch');
        $job=sanitize_key($_POST['job']??''); $key=self::jobkey($job); $j=get_transient($key);
        if(!is_array($j)) wp_send_json_error('Import expired. Upload again.',400);
        $lock=$key.'_lock'; if(!add_option($lock,time(),'','no')) wp_send_json_error('Batch already running. Reload and reimport if necessary.',409);
        try{
            $j=get_transient($key); if(!is_array($j)) throw new RuntimeException('Import expired.');
            $j['retryable']=$j['retryable']??[];
            if(!empty($_POST['retry_failed']) && !$j['pending']){
                foreach($j['retryable'] as $k=>$edit){$j['pending'][$k]=$edit; $j['failed']--; unset($j['errors'][$k]);}
                $j['retryable']=[]; set_transient($key,$j,HOUR_IN_SECONDS);
            }
            $rows=self::rows($j['id'],true);
            foreach(array_slice($j['pending'],0,10,true) as $k=>$edit){
                $r=$rows[$k]??null;
                if($r && $r['original']===$edit['text']){ $j['accepted']++; }
                elseif(!$r || !hash_equals(self::sign($j['id'],$k,$r),$edit['signature'])){ $j['conflicts']++; $j['errors'][$k]=$k.': changed or missing'; }
                else try{
                    $res=self::api('local_remarkupdater_update_feedback',['courseid'=>$j['id'],'userid'=>$r['userid'],'gradeitemid'=>$r['grade_item_id'],'feedback'=>$edit['text']]);
                    if(($res['success']??true)===false) throw new RuntimeException(self::safe_error($res['message']??'Update rejected.'));
                    $j['accepted']++;
                }catch(Throwable $e){$j['failed']++;$j['retryable'][$k]=$edit;$j['errors'][$k]=$k.': '.$e->getMessage();}
                unset($j['pending'][$k]); set_transient($key,$j,HOUR_IN_SECONDS);
                delete_transient(self::cachekey('report_'.$j['id']));
            }
            $result=['remaining'=>count($j['pending']),'accepted'=>$j['accepted'],'failed'=>$j['failed'],'conflicts'=>$j['conflicts'],'unchanged'=>$j['unchanged'],'retryable'=>count($j['retryable']),'errors'=>array_values($j['errors'])];
        }catch(Throwable $e){$error=$e->getMessage();}finally{delete_option($lock);}
        if(isset($error)) wp_send_json_error($error,500); wp_send_json_success($result);
    }
    public static function page(){
        if(!current_user_can('manage_options')) return;
        echo '<div class="wrap"><h1>Remarks Manager</h1><p>Select one course. Export CSV, correct with AI, then import to apply changes automatically.</p>';
        try{
            $id=absint($_POST['courseid']??0); $mode=sanitize_key($_POST['mode']??'');
            if($_SERVER['REQUEST_METHOD']==='POST') self::guard();
            if($mode==='refresh_courses') delete_transient(self::cachekey('courses'));
            if($mode==='refresh_report') delete_transient(self::cachekey('report_'.$id));
            $courses=self::courses();
            echo '<form method="post">';wp_nonce_field('srl_remarks');
            echo '<select id="rm-session"><option value="">Session</option></select> <select id="rm-campus"><option value="">Campus</option></select> <select id="rm-term"><option value="">Term</option></select> <select id="rm-course" name="courseid"><option value="">Select course</option>';
            foreach($courses as $k=>$label){
                preg_match('~\b(20\d{2}/20\d{2})\b~',$label,$session); preg_match('~\b(first|second|third|1st|2nd|3rd)\s*term\b~i',$label,$term);
                $terms=['first'=>'First','1st'=>'First','second'=>'Second','2nd'=>'Second','third'=>'Third','3rd'=>'Third'];
                echo '<option value="'.esc_attr($k).'" data-session="'.esc_attr($session[1]??'Other').'" data-campus="'.esc_attr(substr($label,0,3)).'" data-term="'.esc_attr($terms[strtolower($term[1]??'')]??'Other').'" '.selected($id,$k,false).'>'.esc_html($label).'</option>';
            }
            echo '</select> <button class="button button-primary" name="mode" value="load">Load course</button> <button class="button" name="mode" value="refresh_courses">Refresh Courses</button></form>';
            echo <<<'HTML'
<script>(()=>{const c=document.getElementById('rm-course'), opts=[...c.options].slice(1), filters=['session','campus','term'].map(k=>[k,document.getElementById('rm-'+k)]);const selected=c.selectedOptions[0];for(const [k,e] of filters){for(const v of [...new Set(opts.map(o=>o.dataset[k]))].sort().reverse())e.add(new Option(v,v));if(selected?.dataset[k])e.value=selected.dataset[k];e.addEventListener('change',()=>{c.value='';apply();});}function apply(){for(const o of opts){o.hidden=o.disabled=filters.some(([k,e])=>e.value&&o.dataset[k]!==e.value);}}apply();})();</script>
HTML;
            if(!$id){echo '</div>';return;}
            $rows=self::rows($id,$mode==='import',$stats);
            if($mode==='import'){
                $file=$_FILES['csv']??[]; if(($file['error']??1)!==UPLOAD_ERR_OK||($file['size']??0)>2000000||!is_uploaded_file($file['tmp_name'])) throw new RuntimeException('Invalid CSV upload (maximum 2 MB).');
                $f=fopen($file['tmp_name'],'r'); $head=fgetcsv($f); if(!$head) throw new RuntimeException('Empty CSV.'); $head[0]=preg_replace('/^\xEF\xBB\xBF/','',$head[0]);
                if(array_diff(array_merge(self::HEAD,['signature']),$head)||count(array_unique($head))!==count($head)) throw new RuntimeException('CSV columns missing or duplicated.');
                $j=['id'=>$id,'pending'=>[],'retryable'=>[],'accepted'=>0,'failed'=>0,'conflicts'=>0,'unchanged'=>0,'errors'=>[]]; $seen=[];
                while(($v=fgetcsv($f))!==false){if($v===[null])continue;if(count($v)!==count($head))throw new RuntimeException('Malformed CSV row.');$r=array_combine($head,$v);$k=$r['userid'].':'.$r['grade_item_id'];if(isset($seen[$k]))throw new RuntimeException('Duplicate CSV row.');$seen[$k]=true;
                    if(!isset($rows[$k])||!hash_equals(self::sign($id,$k,$rows[$k]),$r['signature'])){$j['conflicts']++;$j['errors'][$k]=$k.': stale or invalid signature';continue;}
                    $new=trim($r['corrected']); $old=$rows[$k]['original']; if($new===$old||$new==="'".$old){$j['unchanged']++;continue;}
                    if($new===''||strlen($new)>10000||!preg_match('//u',$new)){$j['failed']++;$j['errors'][$k]=$k.': invalid correction';continue;}
                    $j['pending'][$k]=['signature'=>$r['signature'],'text'=>sanitize_textarea_field($new)];
                }fclose($f);$job=wp_generate_password(24,false,false);$job=strtolower($job);set_transient(self::jobkey($job),$j,HOUR_IN_SECONDS);
                echo '<h2>Import progress</h2><pre id="rm-progress">Starting…</pre><button type="button" class="button" id="rm-retry" hidden>Retry batch request</button> <button type="button" class="button" id="rm-retry-failed" hidden>Retry failed remarks</button>';
                $config=wp_json_encode(['url'=>admin_url('admin-ajax.php'),'job'=>$job,'nonce'=>wp_create_nonce('srl_remarks_batch')],JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT);
                echo '<script>const rmConfig='.$config.';</script>';
                echo <<<'HTML'
<script>(()=>{const p=document.getElementById('rm-progress'), b=document.getElementById('rm-retry'), f=document.getElementById('rm-retry-failed');async function run(retry=false){b.hidden=true;f.hidden=true;try{const r=await fetch(rmConfig.url,{method:'POST',credentials:'same-origin',body:new URLSearchParams({action:'srl_remarks_batch',job:rmConfig.job,_ajax_nonce:rmConfig.nonce,retry_failed:retry?'1':''})});const j=await r.json();if(!j.success)throw Error(j.data);const d=j.data;p.textContent=`Accepted: ${d.accepted} | Unchanged: ${d.unchanged} | Conflicts: ${d.conflicts} | Failed: ${d.failed} | Remaining: ${d.remaining}\n`+d.errors.join('\n');if(d.remaining)setTimeout(run,500);else {p.textContent+='\nFinished. Refresh course data to verify.';f.hidden=!d.retryable;}}catch(e){p.textContent+='\n'+e.message;b.hidden=false;}}b.onclick=()=>run();f.onclick=()=>run(true);run();})();</script>
HTML;
            }
            echo '<p>Teacher remarks: '.(int)$stats['teacher'].' | Principal remarks: '.(int)$stats['principal'].' | Empty teacher: '.(int)$stats['empty_teacher'].' | Empty principal: '.(int)$stats['empty_principal'].'</p>';
            echo '<h2>CSV correction template</h2><p>Use the exported CSV as the import template. Preserve all six columns and every identifier, original remark and signature. Edit only corrected. Keep UTF-8 CSV format.</p><textarea readonly rows=5 style="width:100%;max-width:900px" onclick="this.select()">Correct grammar, spelling and punctuation in British English. Use professional, natural British English. Preserve the original assessment and tone; do not soften criticism or exaggerate praise. Leave satisfactory remarks unchanged. Avoid unnecessary rewriting. Edit only the corrected column. Do not change any other column, row identifiers, signatures or row count. Do not invent remarks. Return the complete file as UTF-8 CSV with the same headers: userid,grade_item_id,item_name,original,corrected,signature.</textarea>';
            echo '<p>'.count($rows).' non-empty remarks.</p><form method="post" action="'.esc_url(admin_url('admin-post.php')).'">';wp_nonce_field('srl_remarks');echo '<input type="hidden" name="action" value="srl_remarks_export"><input type="hidden" name="courseid" value="'.$id.'"><button class="button">Export CSV (without student names)</button></form>';
            echo '<form method="post" style="margin:10px 0">';wp_nonce_field('srl_remarks');echo '<input type="hidden" name="courseid" value="'.$id.'"><button class="button" name="mode" value="refresh_report">Refresh Course Data</button></form>';
            echo '<form method="post" enctype="multipart/form-data" style="margin:15px 0">';wp_nonce_field('srl_remarks');echo '<input type="hidden" name="courseid" value="'.$id.'"><input type="file" name="csv" accept=".csv" required><button class="button button-primary" name="mode" value="import">Import and update Moodle</button></form>';
        }catch(Throwable $e){echo '<div class="notice notice-error"><p>'.esc_html($e->getMessage()).'</p></div>';}echo '</div>';
    }
}
SRL_Remarks_Admin::init();
