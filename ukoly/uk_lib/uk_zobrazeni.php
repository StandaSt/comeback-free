<?php
/* Pomocne zobrazeni bez zapisove logiky; formulare maji vlastni token i verzi zadani. */
declare(strict_types=1);
require_once __DIR__.'/uk_stavy.php';
require_once __DIR__.'/../../common/lib/ochrana_crf.php';
function uk_url(string $page,array $params=[]): string {return cb_root_url('index.php?'.http_build_query(['m'=>'ukoly','page'=>$page]+$params));}
function uk_form_start(string $endpoint,?array $task=null,bool $upload=false): void
{
    echo '<form class="uk-form" method="post" action="'.h(cb_root_url('ukoly/uk_ajax/'.$endpoint.'.php')).'"'.($upload?' enctype="multipart/form-data"':'').'>';
    echo '<input type="hidden" name="cb_crf" value="'.h(cb_crf_token()).'">';
    if($task)echo '<input type="hidden" name="id" value="'.(int)$task['id'].'"><input type="hidden" name="verze" value="'.(int)$task['verze'].'">';
}
function uk_cas(?string $time): string {return $time?(new DateTimeImmutable($time))->format('d. m. Y H:i'):'Bez termínu';}
function uk_jmeno(mysqli $db,int $user): string
{
    static $names=[];
    if(!isset($names[$user]))$names[$user]=(string)(uk_sql($db,'SELECT '.cb_osoba_jmeno_sql('p.id_person').' jmeno FROM hr_person p WHERE p.id_user=?',[$user])->get_result()->fetch_assoc()['jmeno']??'Uživatel #'.$user);
    return $names[$user];
}
