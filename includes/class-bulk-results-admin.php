<?php
if (!defined('ABSPATH')) exit;

class SRL_Bulk_Results_Admin {
    const LIMIT = 50;
    public static function init() {
        add_action('admin_menu', function () {
            add_submenu_page('srl-results', 'Bulk Report Cards', 'Bulk Report Cards', 'manage_options', 'srl-bulk-results', [__CLASS__, 'page']);
        }, 20);
        add_action('admin_post_srl_bulk_results', [__CLASS__, 'download']);
    }
    private static function guard() {
        if (!current_user_can('manage_options')) wp_die('Not authorised.', '', ['response'=>403]);
        if (!srl_moodle_token()) wp_die('Moodle API token not configured.');
    }
    private static function courses() {
        $e = srl_moodle_endpoint(); $t = srl_moodle_token();
        $all = SRL_Moodle_API::fetch_all_courses($e, $t);
        if (!is_array($all) || isset($all['exception'])) throw new RuntimeException('Unable to retrieve courses.');
        $out = [];
        foreach ([4,13] as $root) {
            if (srl_campus_root() && srl_campus_root() !== $root) continue;
            $cats = SRL_Moodle_API::fetch_campus_categories($e,$t,$root);
            if (!is_array($cats)) throw new RuntimeException('Unable to verify campus.');
            foreach ($all as $c) {
                if (!is_array($c) || empty($c['id']) || empty($c['visible']) || !in_array((int)($c['categoryid'] ?? 0),$cats,true)) continue;
                $out[(int)$c['id']] = ($root===4?'UGH':'OKO').' — '.$c['fullname'];
            }
        }
        asort($out); return $out;
    }
    private static function roster($id) {
        $rows = srl_fetch_enrolled_students(srl_moodle_endpoint(),srl_moodle_token(),$id);
        if (!is_array($rows) || !$rows) throw new RuntimeException('No student roster available.');
        $out=[]; foreach ($rows as $row) if (!empty($row['id'])) $out[(int)$row['id']]=$row;
        uasort($out,function($a,$b){return strcasecmp($a['fullname'],$b['fullname']);}); return $out;
    }
    private static function eligible($row) {
        return !empty($row['idnumber']) && !str_ends_with($row['idnumber'],'-DEBT');
    }
    public static function page() {
        self::guard();
        echo '<div class="wrap"><h1>Bulk Report Cards</h1><p>Select a class and students. Published results only; outstanding-fee accounts are excluded. Maximum '.self::LIMIT.' per download.</p>';
        try {
            $courses=self::courses(); $id=absint($_GET['courseid']??0);
            echo '<form method="get"><input type="hidden" name="page" value="srl-bulk-results"><label for="srl-course">Class / term / session </label><select id="srl-course" name="courseid"><option value="0">Select a class</option>';
            foreach($courses as $cid=>$name) echo '<option value="'.esc_attr($cid).'"'.selected($id,$cid,false).'>'.esc_html($name).'</option>';
            echo '</select> <button class="button">Load students</button></form>';
            if (!$id) {echo '</div>';return;}
            if (!isset($courses[$id])) throw new RuntimeException('Course not allowed.');
            $info=srl_fetch_course_details(srl_moodle_endpoint(),srl_moodle_token(),$id);
            if (empty($info['course_complete'])) throw new RuntimeException('Results have not been released.');
            $rows=self::roster($id);
            echo '<form method="post" action="'.esc_url(admin_url('admin-post.php')).'"><input type="hidden" name="action" value="srl_bulk_results"><input type="hidden" name="courseid" value="'.esc_attr($id).'">';
            wp_nonce_field('srl_bulk_results');
            echo '<p><label for="srl-search">Search students </label><input id="srl-search" type="search"> <span id="srl-count" aria-live="polite">0 selected</span></p><table class="widefat striped" id="srl-roster"><thead><tr><th><input type="checkbox" id="srl-all" aria-label="Select visible eligible students"></th><th>Student</th><th>Status</th></tr></thead><tbody>';
            foreach($rows as $uid=>$row) {
                $ok=self::eligible($row);
                echo '<tr><td><input type="checkbox" name="students[]" value="'.esc_attr($uid).'" aria-label="'.esc_attr($row['fullname']).'"'.disabled(!$ok,true,false).'></td><td>'.esc_html($row['fullname']).'</td><td>'.($ok?'Available':'Blocked / missing access code').'</td></tr>';
            }
            echo '</tbody></table><p><label><input type="radio" name="format" value="pdf" checked> Combined PDF</label> &nbsp; <label><input type="radio" name="format" value="zip"> Individual PDFs (ZIP)</label></p><button class="button button-primary" id="srl-download" disabled>Generate report cards</button></form>';
            echo '<script>(function(){const table=document.getElementById("srl-roster"),rows=[...table.tBodies[0].rows],all=document.getElementById("srl-all"),search=document.getElementById("srl-search"),boxes=rows.map(r=>r.querySelector("input"));function update(){const n=boxes.filter(b=>b.checked).length;document.getElementById("srl-count").textContent=n+" selected";document.getElementById("srl-download").disabled=!n||n>50;const visible=rows.filter(r=>!r.hidden).map(r=>r.querySelector("input")).filter(b=>!b.disabled);all.checked=visible.length>0&&visible.every(b=>b.checked);all.indeterminate=!all.checked&&visible.some(b=>b.checked);}search.addEventListener("input",()=>{rows.forEach(r=>r.hidden=!r.cells[1].textContent.toLowerCase().includes(search.value.toLowerCase()));update();});all.addEventListener("change",()=>{rows.filter(r=>!r.hidden).forEach(r=>{const b=r.querySelector("input");if(!b.disabled)b.checked=all.checked;});update();});boxes.forEach(b=>b.addEventListener("change",update));update();})();</script>';
        } catch(Throwable $ex) {echo '<div class="notice notice-error"><p>'.esc_html($ex->getMessage()).'</p></div>';}
        echo '</div>';
    }
    public static function download() {
        self::guard(); check_admin_referer('srl_bulk_results');
        $id=absint($_POST['courseid']??0); $input=$_POST['students']??[];
        if (!is_array($input) || count($input)>self::LIMIT || !$input) wp_die('Select between 1 and '.self::LIMIT.' students.');
        foreach($input as $v) if (!is_scalar($v) || !ctype_digit((string)$v) || !(int)$v) wp_die('Invalid student selection.');
        $ids=array_unique(array_map('intval',$input)); $format=$_POST['format']??'pdf';
        if (!in_array($format,['pdf','zip'],true)) wp_die('Invalid output format.');
        $tmp=null; $zip=null; $level=ob_get_level(); ob_start();
        try {
            if (!isset(self::courses()[$id])) throw new RuntimeException('Course not allowed.');
            $e=srl_moodle_endpoint();$t=srl_moodle_token();$info=srl_fetch_course_details($e,$t,$id);
            if (empty($info['course_complete'])) throw new RuntimeException('Results have not been released.');
            $roster=self::roster($id);
            foreach($ids as $uid) if (!isset($roster[$uid]) || !self::eligible($roster[$uid])) throw new RuntimeException('A selected student is not eligible. Reload the roster.');
            $ann=srl_fetch_announcements($e,$t,$id);$staff=srl_fetch_staff($e,$t,$id);
            $generator=new SRL_PDF_Generator();
            if ($format==='zip') {
                if (!class_exists('ZipArchive')) throw new RuntimeException('PHP ZIP extension is unavailable.');
                $tmp=tempnam(sys_get_temp_dir(),'srl_'); if (!$tmp) throw new RuntimeException('Unable to create temporary archive.');
                $zip=new ZipArchive(); if ($zip->open($tmp,ZipArchive::OVERWRITE)!==true) throw new RuntimeException('Unable to open archive.');
            } else $pdf=$generator->create_document('PCA Report Cards');
            foreach($roster as $uid=>$row) {
                if (!in_array($uid,$ids,true)) continue;
                $grades=srl_fetch_grades($e,$t,$uid,$id);$g=$grades['usergrades'][0]??[];
                if ((int)($g['userid']??0)!==$uid || (int)($g['courseid']??0)!==$id || empty($g['gradeitems']) || ($g['useridnumber']??'')!==$row['idnumber']) throw new RuntimeException('Unable to verify result for '.$row['fullname'].'. No batch was released.');
                $data=['grades_data'=>$grades,'student_data'=>srl_fetch_student_details($e,$t,$row['idnumber']),'course_info'=>$info,'announcements'=>$ann,'staff'=>$staff];
                if ($format==='zip') $pdf=$generator->create_document('Report Card - '.$row['fullname']);
                $generator->append_report_card($pdf,$data);
                if ($format==='zip' && !$zip->addFromString('student-'.$uid.'-'.sanitize_file_name($row['fullname']).'.pdf',$pdf->Output('','S'))) throw new RuntimeException('Unable to add PDF to archive.');
            }
            if ($format==='zip') {if (!$zip->close()) throw new RuntimeException('Unable to finalise archive.');$zip=null;$bytes=file_get_contents($tmp);if ($bytes===false) throw new RuntimeException('Unable to read archive.');}
            else $bytes=$pdf->Output('','S');
            if ($tmp) {unlink($tmp);$tmp=null;}
            // Record successful generation without storing report contents or access codes.
            do_action('srl_bulk_results_generated',get_current_user_id(),$id,$ids,$format);
            error_log('SRL bulk report generation: '.wp_json_encode(['site'=>get_current_blog_id(),'admin'=>get_current_user_id(),'course'=>$id,'students'=>array_values($ids),'format'=>$format]));
            while(ob_get_level()>$level) ob_end_clean();
            if (headers_sent()) throw new RuntimeException('Cannot send download: headers already sent.');
            nocache_headers(); header('Content-Type: '.($format==='zip'?'application/zip':'application/pdf'));header('Content-Disposition: attachment; filename="PCA-course-'.$id.'.'.$format.'"'); echo $bytes; exit;
        } catch(Throwable $ex) {
            if ($zip instanceof ZipArchive) {try {$zip->close();} catch(Throwable $ignored){}}
            if ($tmp && is_file($tmp)) unlink($tmp);
            while(ob_get_level()>$level) ob_end_clean();
            wp_die(esc_html($ex->getMessage()));
        }
    }
}
SRL_Bulk_Results_Admin::init();
