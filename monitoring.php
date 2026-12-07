<?php
require __DIR__.'/../config.php'; require_admin(); $title='Monitoring Real-time'; $active='monitoring'; $id=(int)($_GET['id']??0);
$kelasReq=trim((string)($_GET['kelas']??''));
function mon_url(int $eid,string $kelas): string { return 'monitoring.php?'.http_build_query(array_filter(['id'=>$eid?:null,'kelas'=>$kelas!==''?$kelas:null],fn($v)=>$v!==null)); }
ensure_cbt_tables();
$pdo=db();

/* Akun guru hanya membaca monitoring; perubahan pengerjaan tetap hak administrator. */
if(is_teacher() && $_SERVER['REQUEST_METHOD']==='POST'){http_response_code(403);exit('Akun guru hanya memiliki akses pengawasan baca-saja.');}

/* Buka blokir siswa: ujian dilanjutkan, hitungan pindah tab dimulai lagi dari 0 (riwayat tetap tersimpan). */
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='unblock'){
 verify_csrf(); $aid=(int)($_POST['attempt_id']??0); $back=mon_url($id,$kelasReq);
 $st=$pdo->prepare("SELECT id,exam_id FROM attempts WHERE id=? AND status='disconnected'");$st->execute([$aid]);$a=$st->fetch();
 if(!$a){flash('danger','Siswa tidak ditemukan atau tidak sedang diblokir.');redirect($back);}
 $pdo->prepare("UPDATE attempts SET status='ongoing',finished_at=NULL,score=0,correct_count=0 WHERE id=?")->execute([$aid]);
 $pdo->prepare("UPDATE exam_security_events SET event_type='tab_exit_reset' WHERE attempt_id=? AND event_type='tab_exit'")->execute([$aid]);
 $pdo->prepare("INSERT INTO exam_security_events(attempt_id,event_type) VALUES(?,'admin_unblock')")->execute([$aid]);
 flash('success','Blokir dibuka. Siswa dapat melanjutkan ujian; jawaban sebelumnya tetap tersimpan.'); redirect(mon_url((int)$a['exam_id'],$kelasReq));
}

/* Paksa selesai: peserta yang masih mengerjakan diselesaikan & dinilai dari jawaban tersimpan. */
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='force_finish'){
 verify_csrf(); $aid=(int)($_POST['attempt_id']??0);
 $st=$pdo->prepare("SELECT id,exam_id FROM attempts WHERE id=? AND status='ongoing'");$st->execute([$aid]);$a=$st->fetch();
 if(!$a){flash('danger','Peserta tidak sedang mengerjakan.');redirect(mon_url($id,$kelasReq));}
 finalize_attempt((int)$a['id'],(int)$a['exam_id'],'finished');
 flash('success','Ujian peserta diselesaikan dan dinilai.'); redirect(mon_url((int)$a['exam_id'],$kelasReq));
}
/* Reset peserta: hapus pengerjaan (jawaban, riwayat pelanggaran) agar peserta dapat mengulang dari awal. */
if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['action']??'')==='reset_attempt'){
 verify_csrf(); $aid=(int)($_POST['attempt_id']??0);
 $st=$pdo->prepare("SELECT id,exam_id FROM attempts WHERE id=?");$st->execute([$aid]);$a=$st->fetch();
 if(!$a){flash('danger','Data pengerjaan tidak ditemukan.');redirect(mon_url($id,$kelasReq));}
 try{
  $pdo->beginTransaction();
  $pdo->prepare("DELETE FROM answers WHERE attempt_id=?")->execute([$aid]);
  $pdo->prepare("DELETE FROM exam_security_events WHERE attempt_id=?")->execute([$aid]);
  $pdo->prepare("DELETE FROM attempts WHERE id=?")->execute([$aid]);
  $pdo->commit(); flash('success','Pengerjaan peserta direset. Peserta dapat mengulang ujian dari awal.');
 }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();flash('danger','Gagal mereset pengerjaan peserta.');}
 redirect(mon_url((int)$a['exam_id'],$kelasReq));
}

fix_blocked_scores();
$exams=$pdo->query("SELECT id,title,class_name FROM exams WHERE status<>'draft' ORDER BY id DESC")->fetchAll();
if(is_teacher()){ $allowedIds=teacher_exam_ids(); $exams=array_values(array_filter($exams,fn($x)=>in_array((int)$x['id'],$allowedIds,true))); }
$examId=$id?:($exams[0]['id']??0);
if(is_teacher() && $examId && !teacher_can_access_exam($examId)){http_response_code(403);exit('Akses ditolak. Ujian ini tidak ditugaskan kepada akun guru Anda.');}
$examRow=null;foreach($exams as $x){if((int)$x['id']===(int)$examId){$examRow=$x;break;}}
/* Daftar kelas yang boleh mengikuti ujian ini (untuk filter). Guru wajib memilih satu kelas agar data tidak terlalu banyak. */
$classCounts=[];
foreach($pdo->query("SELECT class_name,COUNT(*) n FROM users WHERE role='student' AND class_name IS NOT NULL AND class_name<>'' GROUP BY class_name ORDER BY class_name") as $c){ if(!$examRow||exam_allows_class($examRow['class_name'],$c['class_name'])) $classCounts[$c['class_name']]=(int)$c['n']; }
$kelas=$kelasReq; if($kelas!=='' && !isset($classCounts[$kelas])) $kelas='';
if(is_teacher() && $kelas==='') $kelas=(string)(array_key_first($classCounts)??'');
$st=$pdo->prepare("SELECT u.full_name,u.class_name,a.id,a.started_at,a.finished_at,a.score,a.status,a.correct_count,(SELECT COUNT(*) FROM answers x WHERE x.attempt_id=a.id AND x.answer IS NOT NULL) answered,(SELECT COUNT(*) FROM questions q WHERE q.exam_id=?) total_q FROM users u LEFT JOIN attempts a ON a.student_id=u.id AND a.exam_id=? WHERE u.role='student'".($kelas!==''?' AND u.class_name=?':'')." ORDER BY u.class_name,u.full_name");
$st->execute($kelas!==''?[$examId,$examId,$kelas]:[$examId,$examId]);
/* hanya siswa dari kelas yang diizinkan untuk ujian ini */
$rows=array_values(array_filter($st->fetchAll(),fn($r)=>!$examRow||exam_allows_class($examRow['class_name'],$r['class_name'])));
$events=[];
if($examId){
 $ev=$pdo->prepare("SELECT s.attempt_id,s.event_type,s.created_at FROM exam_security_events s JOIN attempts a ON a.id=s.attempt_id WHERE a.exam_id=? ORDER BY s.created_at,s.id");$ev->execute([$examId]);
 foreach($ev as $r)$events[$r['attempt_id']][]=$r;
}
$evLabel=['tab_exit'=>'Keluar / pindah tab','tab_exit_reset'=>'Keluar / pindah tab (sudah direset)','admin_unblock'=>'Blokir dibuka oleh admin'];
$nStart=0;$nDone=0;$nBlock=0;$nTab=0;
foreach($rows as $r){if($r['id']){$nStart++;if($r['status']==='finished')$nDone++;if($r['status']==='disconnected')$nBlock++;$nTab+=count(array_filter($events[$r['id']]??[],fn($e)=>$e['event_type']==='tab_exit'));}}
$statusLabel=['ongoing'=>'mengerjakan','finished'=>'selesai','disconnected'=>'diblokir'];
require 'partials/header.php'; ?>
<div class="page-head"><div><h1>Monitoring Ujian</h1><p>Pantau peserta, pelanggaran pindah tab, dan buka blokir siswa.</p></div><select onchange="location='monitoring.php?id='+this.value"><?php foreach($exams as $x): ?><option value="<?=$x['id']?>" <?=$x['id']==$examId?'selected':''?>><?=e($x['title'])?> · <?=e(exam_class_label($x['class_name']))?></option><?php endforeach;?></select></div>
<style>.class-filter{display:flex;gap:8px;flex-wrap:wrap;padding:0 28px 14px}.class-filter .chip{display:inline-flex;align-items:center;gap:7px;min-height:38px;padding:7px 14px;border:1px solid #dce7f2;border-radius:99px;background:#fff;color:#33506d;font-size:13px;font-weight:600}.class-filter .chip small{background:#edf3fa;color:#5d7893;border-radius:99px;padding:1px 8px;font-size:11px}.class-filter .chip:hover{border-color:#1f6fe5}.class-filter .chip.on{background:#1f6fe5;border-color:#1f6fe5;color:#fff}.class-filter .chip.on small{background:rgba(255,255,255,.22);color:#fff}.class-hint{padding:0 28px 12px;margin:0;color:#6b7f95;font-size:12px}@media(max-width:1024px){.class-filter,.class-hint{padding-left:16px;padding-right:16px}.class-filter{flex-wrap:nowrap;overflow-x:auto;-webkit-overflow-scrolling:touch}.class-filter .chip{flex:none}}</style>
<nav class="class-filter" aria-label="Pilih kelas"><?php if(is_admin()): ?><a class="chip <?=$kelas===''?'on':''?>" href="<?=e(mon_url((int)$examId,''))?>">Semua kelas</a><?php endif; foreach($classCounts as $cn=>$cnt): ?><a class="chip <?=((string)$cn===$kelas)?'on':''?>" href="<?=e(mon_url((int)$examId,(string)$cn))?>"><?=e($cn)?> <small><?=$cnt?></small></a><?php endforeach; ?></nav>
<?php if(is_teacher()): ?><p class="class-hint">Data ditampilkan per kelas. Pilih kelas yang Anda awasi.</p><?php endif; ?>
<div class="stats"><div class="stat blue"><span>Sudah Mulai</span><b><?=$nStart?> / <?=count($rows)?></b></div><div class="stat green"><span>Selesai</span><b><?=$nDone?></b></div><div class="stat orange"><span>Diblokir</span><b><?=$nBlock?></b></div><div class="stat purple"><span>Pelanggaran Pindah Tab</span><b><?=$nTab?></b></div></div>
<section class="panel"><div class="livebar"><b id="last">Auto refresh 10 detik</b><span class="live">● LIVE</span></div><div class="table-wrap"><table class="table"><thead><tr><th>No</th><th>Nama</th><th>Kelas</th><th>Progress</th><th>Mulai</th><th>Nilai</th><th>Pindah Tab</th><th>Status</th><?php if(is_admin()): ?><th>Aksi</th><?php endif; ?></tr></thead><tbody id="monitor">
<?php foreach($rows as $i=>$r): $ev=$events[$r['id']]??[]; $cnt=count(array_filter($ev,fn($e)=>$e['event_type']==='tab_exit')); $tq=(int)($r['total_q']??0); $pr=$tq?min(100,round(($r['answered']??0)/$tq*100)):0; ?>
<tr><td><?=$i+1?></td><td><b><?=e($r['full_name'])?></b></td><td><?=e($r['class_name'])?></td>
<td><div class="progress"><i style="width:<?=$pr?>%"></i></div> <?=$r['answered']??0?>/<?=$tq?></td>
<td><?=e($r['started_at']??'-')?></td><td><?=$r['id']?e($r['score']):'-'?></td>
<td><?php if(!$r['id']): ?>-<?php elseif($ev): ?><details class="tab-log"><summary><span class="badge <?=$cnt>=3?'danger':($cnt>0?'draft':'active')?>"><?=$cnt?> / 3</span></summary><ul><?php foreach($ev as $x): ?><li class="<?=$x['event_type']!=='tab_exit'?'muted-ev':''?>"><?=e($x['created_at'])?> — <?=e($evLabel[$x['event_type']]??$x['event_type'])?></li><?php endforeach; ?></ul></details><?php else: ?><span class="badge active">0 / 3</span><?php endif; ?></td>
<td><span class="badge <?=$r['status']==='ongoing'?'active':($r['status']==='disconnected'?'danger':'finished')?>"><?=e($statusLabel[$r['status']??'']??'belum mulai')?></span></td>
<?php if(is_admin()): ?><td><?php if(!$r['id']): ?>—<?php else: ?><div class="mon-actions"><?php if($r['status']==='disconnected'): ?><form method="post" data-confirm="Buka blokir <?=e($r['full_name'])?>? Siswa dapat melanjutkan ujian dan hitungan pindah tab diulang dari 0." data-confirm-type="primary" data-confirm-ok="Buka Blokir"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="unblock"><input type="hidden" name="attempt_id" value="<?=$r['id']?>"><button class="btn primary">🔓 Buka Blokir</button></form><?php elseif($r['status']==='ongoing'): ?><form method="post" data-confirm="Selesaikan ujian <?=e($r['full_name'])?> sekarang? Jawaban yang sudah tersimpan akan dinilai." data-confirm-type="primary" data-confirm-ok="Ya, Selesaikan"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="force_finish"><input type="hidden" name="attempt_id" value="<?=$r['id']?>"><button class="btn ghost">✔ Selesaikan</button></form><?php endif; ?><form method="post" data-confirm="Reset pengerjaan <?=e($r['full_name'])?>? Semua jawaban dan riwayat pelanggaran peserta ini dihapus dan peserta dapat mengulang dari awal." data-confirm-title="Reset Peserta?" data-confirm-ok="Ya, Reset"><input type="hidden" name="csrf" value="<?=e(csrf_token())?>"><input type="hidden" name="action" value="reset_attempt"><input type="hidden" name="attempt_id" value="<?=$r['id']?>"><button class="btn ghost danger-text">↺ Reset</button></form></div><?php endif; ?></td><?php endif; ?></tr>
<?php endforeach;?>
<?php if(!$rows): ?><tr><td colspan="<?=is_admin()?9:8?>" class="empty">Belum ada peserta untuk ujian ini.</td></tr><?php endif; ?>
</tbody></table></div></section>
<script>setInterval(()=>{if(document.querySelector('details.tab-log[open]')||document.hidden)return;location.reload()},10000)</script><?php require 'partials/footer.php'; ?>
