<?php
/* Co-Tym: delegace, vymena a odebirani resitelu se zachovanim historie a okamzitym odebranim pristupu. */
declare(strict_types=1);
require_once __DIR__.'/uk_tym_zadani_vytvorit.php';
require_once __DIR__.'/uk_tym_vetve_stav.php';

/** Vymena zachova stejnou vetev a kontext; delegace vytvori nizsi hranici viditelnosti. */
function uk_tym_predat(mysqli $db,array $a,array $d): int
{
    uk_tym_vyzaduj_pravo($a,'predava_ukoly');
    return uk_tym_zmenit($db,$a,$d,static function(array $t,array $c)use($db,$a,$d):void{
        $branch=(int)($d['prideleni']??0);$mode=(string)($d['zpusob']??'predat');$selected=null;
        foreach($c['prideleni'] as $p)if((int)$p['id']===$branch&&(int)$p['zadani']===(int)$t['id'])$selected=$p;
        if(!$selected)throw new DomainException('Přidělení neexistuje.');
        $branches = uk_tym_vetve_stav($c);
        if ($t['stav'] === 'hotovo' || in_array($selected['stav'], ['hotovo','uzavreno'], true)) {
            throw new DomainException('Obsazení odevzdané práce lze změnit po vrácení k dopracování.');
        }
        $issuer=uk_tym_je($a,(int)$selected['zadal_typ'],(int)$selected['zadal']);
        $manager=$c['pristup']['plny']||$issuer;
        if(!$manager)uk_tym_vlastni_prideleni($a,$c,$branch);
        $reason=uk_text($d,'obsah',4000);
        if(!in_array($mode,['predat','nahradit','pridat','odebrat'],true))throw new DomainException('Neplatný způsob předání.');
        if (!isset($branches[$branch]) && ($selected['nadrazene_id'] || $mode !== 'nahradit')) {
            throw new DomainException('Přímé přidělení bez řešitele obnovíte jeho výměnou.');
        }
        if($t['typ']==='projekt'&&($mode==='predat'||$mode==='pridat'))throw new DomainException('Projekt má jednoho řešitele; můžete jej vyměnit nebo vytvořit úkoly.');
        if($mode!=='predat'&&!$manager)throw new DomainException('Obsazení mění zadavatel přidělení.');
        $newPeople = [];
        if($mode==='odebrat'){
            $member=(int)($d['ucastnik']??0);
            if($t['typ']==='projekt')throw new DomainException('U projektu použijte výměnu řešitele.');
            $removed=null;foreach($c['ucastnici'] as $m)if((int)$m['id']===$member&&(int)$m['prideleni']===$branch&&$m['odebran']===null)$removed=$m;
            if(!$removed)throw new DomainException('Účastník již není aktivní.');
            if (!$selected['nadrazene_id'] && count($branches[$branch]['clenove'] ?? []) === 1) {
                throw new DomainException('Posledního přímého řešitele nahraďte jiným.');
            }
            uk_sql($db,'UPDATE uk_ucastnik SET odebran=NOW() WHERE id=? AND prideleni=? AND odebran IS NULL',[$member,$branch]);
            if(!$db->affected_rows)throw new DomainException('Účastník již není aktivní.');
            // Odebrany zadavatel delegace nesmi ponechat zadni vstup pres sve stare delegace.
            foreach($c['prideleni'] as $child)if((int)$child['nadrazene_id']===$branch&&
                (count($branches[$branch]['clenove'])===1||uk_tym_je(['typ'=>(int)$removed['uzivatel_typ'],'id'=>(int)$removed['uzivatel']],(int)$child['zadal_typ'],(int)$child['zadal']))){
                $ids=uk_tym_potomci($c['prideleni'],(int)$child['id']);$marks=implode(',',array_fill(0,count($ids),'?'));uk_sql($db,'UPDATE uk_ucastnik SET odebran=NOW() WHERE prideleni IN ('.$marks.') AND odebran IS NULL',$ids);
            }
        }else{
            $people=uk_tym_prijemci_overit($db,$a,(array)($d['prijemci']??[]),$t['typ']);
            if($mode==='predat'){
                $branch=uk_tym_prideleni_vlozit($db,(int)$t['id'],$a,$people,$branch);
                $newPeople=$people;
            }
            else{
                if($mode==='nahradit'){
                    // Nahrazeni cele vetve zrusi i stare delegace, aby odebrany vedouci nezanechal zadni pristup.
                    $ids=uk_tym_potomci($c['prideleni'],$branch);
                    $marks=implode(',',array_fill(0,count($ids),'?'));
                    uk_sql($db,'UPDATE uk_ucastnik SET odebran=NOW() WHERE prideleni IN ('.$marks.') AND odebran IS NULL',$ids);
                    uk_sql($db,"UPDATE uk_prideleni SET stav='nabidnuto',prijato=NULL WHERE id=?",[$branch]);
                }
                foreach($people as $person){
                    $exists=uk_sql($db,'SELECT id FROM uk_ucastnik WHERE prideleni=? AND uzivatel_typ=? AND uzivatel=? AND odebran IS NULL LIMIT 1',[$branch,$person['typ'],$person['id']])->get_result()->fetch_assoc();
                    if(!$exists){
                        uk_sql($db,'INSERT INTO uk_ucastnik(prideleni,uzivatel_typ,uzivatel) VALUES(?,?,?)',[$branch,$person['typ'],$person['id']]);
                        $newPeople[]=$person;
                    }
                }
            }
        }
        uk_tym_historie($db,(int)$t['id'],$a,$mode,$reason,[],$branch);
        // Členové, kteří už byli přiděleni, nedostanou další výzvu k převzetí.
        uk_tym_oznameni($db,$a,(int)$t['id'],$t['typ']==='projekt'?'projekt_zadani':'zadani','tym-predani:'.$t['id'].':'.((int)$t['verze']+1),$newPeople,$branch);
    });
}

/** Potomky vypocita nad jednou davkou; hloubka delegace nezpusobi dalsi SQL dotazy. */
function uk_tym_potomci(array $assignments,int $root): array
{
    $ids=[$root=>true];do{$old=count($ids);foreach($assignments as $p)if(isset($ids[(int)($p['nadrazene_id']??0)]))$ids[(int)$p['id']]=true;}while(count($ids)!==$old);
    return array_keys($ids);
}
