<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of RoiService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Roi\RoiService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetRoiService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to RoiService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */
final class CementSheetRoiService
{
    private static function q(string $sql,array $p=[]): PDOStatement {return CementSheetSalesIntegrationService::query($sql,$p);}
    private static function activity(int $id): array
    { $a=CementSheetActivityService::find($id);if(!$a)throw new InvalidArgumentException('Activity not found');return $a; }
    private static function codes(mixed $v): array
    {
        if(!is_array($v)||!array_is_list($v)||count($v)>2000)throw new InvalidArgumentException('Use a list with at most 2000 codes');
        $out=[];foreach($v as $s)$out[]=CementSheetSalesIntegrationService::text($s,120,'code');return array_values(array_unique($out));
    }
    public static function save(int $id,array $d): void
    {
        Access::need('effectiveness',Access::EDIT);self::activity($id);
        $cohort=self::codes($d['cohort']??[]);$controls=self::codes($d['controls']??[]);
        if(array_intersect($cohort,$controls))throw new InvalidArgumentException('Treatment and control cohorts must not overlap');
        $links=$d['participant_links']??[];
        if(!is_array($links)||count($links)>4000)throw new InvalidArgumentException('Invalid participant links');
        foreach($links as $r){if(!is_array($r))throw new InvalidArgumentException('Invalid participant link');CementSheetSalesIntegrationService::text($r['participant_id']??null,100,'participant ID');if(!in_array($r['customer_code']??null,$cohort,true))throw new InvalidArgumentException('Participant customer must be in the cohort');}
        $flags=self::codes($d['flags']??[]);
        $config=['cohort'=>$cohort,'controls'=>$controls,'product_groups'=>self::codes($d['product_groups']??$d['skus']??[]),
            'participant_links'=>$links,'control_evidence'=>mb_substr((string)($d['control_evidence']??''),0,1000),
            'flags'=>$flags,'objective'=>mb_substr((string)($d['objective']??''),0,1000)];
        if($controls && trim($config['control_evidence'])==='')throw new InvalidArgumentException('Document the matching method before using controls');
        Database::tx(function()use($id,$config){
            self::q('INSERT INTO roi_programs(sbu_id,activity_id,config_json) VALUES(?,?,?) ON DUPLICATE KEY UPDATE config_json=VALUES(config_json),updated_at=NOW(),finance_approved_by=NULL,finance_approved_at=NULL',[Sbu::id(),$id,json_encode($config,JSON_THROW_ON_ERROR)]);
            CementSheetSalesIntegrationService::bump(Sbu::id());Audit::log('ROI_COHORT_CHANGED','activity',$id,$config);
        });
    }
    public static function approve(int $id,array $d): void
    {
        Access::need('effectiveness',Access::APPROVE);self::activity($id);
        $cost=$d['cost']??null;$margin=$d['margin']??null;
        if(!is_numeric($cost)||!is_finite((float)$cost)||(float)$cost<=0||(float)$cost>1e12||!is_numeric($margin)||!is_finite((float)$margin)||(float)$margin<0||(float)$margin>1)throw new InvalidArgumentException('Positive cost and margin fraction between 0 and 1 required');
        $version=CementSheetSalesIntegrationService::text($d['finance_version']??null,120,'Finance approval reference / margin version');
        $reason=CementSheetSalesIntegrationService::text($d['cost_evidence']??null,1000,'cost breakdown and approval evidence');
        Database::tx(function()use($id,$cost,$margin,$version,$reason){
            $exists=self::q('SELECT activity_id FROM roi_programs WHERE sbu_id=? AND activity_id=? FOR UPDATE',[Sbu::id(),$id])->fetchColumn();
            if(!$exists)throw new InvalidArgumentException('Save the cohort first');
            self::q('UPDATE roi_programs SET cost=?,margin=?,finance_approved_by=?,finance_approved_at=NOW(),finance_version=?,updated_at=NOW() WHERE sbu_id=? AND activity_id=?',[$cost,$margin,Auth::user()['id'],$version,Sbu::id(),$id]);
            Audit::log('ROI_FINANCE_APPROVED','activity',$id,['cost'=>$cost,'margin'=>$margin,'version'=>$version,'evidence'=>$reason]);CementSheetSalesIntegrationService::bump(Sbu::id());
        });
    }
    public static function decide(int $id,array $d): void
    {
        Access::need('effectiveness',Access::APPROVE);self::activity($id);
        $decision=(string)($d['decision']??'');if(!in_array($decision,['Scale','Repeat','Review','Stop / fix'],true))throw new InvalidArgumentException('Invalid decision');
        $reason=CementSheetSalesIntegrationService::text($d['reason']??null,1000,'decision reason');
        Database::tx(function()use($id,$decision,$reason){
            self::q('INSERT INTO roi_decisions(sbu_id,activity_id,decision,reason,actor_id) VALUES(?,?,?,?,?)',[Sbu::id(),$id,$decision,$reason,Auth::user()['id']]);Audit::log('ROI_DECISION','activity',$id,['decision'=>$decision,'reason'=>$reason]);
        });
    }
    /** Product groups replace SKUs; configs saved before the change still carry a 'skus' key. */
    public static function groups(array $config): array {return $config['product_groups']??$config['skus']??[];}
    private static function evidence(int $sbu,array $codes,array $skus,array $range,string $today): array
    {
        [$from,$to]=$range;$days=CementSheetRoiMath::date($from)->diff(CementSheetRoiMath::date($to))->days;
        if($to>$today)return ['value'=>null,'state'=>'Observing','from'=>$from,'to_exclusive'=>$to];
        $count=(int)self::q('SELECT COUNT(*) FROM sales_coverage WHERE sbu_id=? AND sales_day>=? AND sales_day<?',[$sbu,$from,$to])->fetchColumn();
        if($count!==$days)return ['value'=>null,'state'=>'Not loaded','from'=>$from,'to_exclusive'=>$to,'missing_days'=>$days-$count];
        if(!$codes)return ['value'=>null,'state'=>'No cohort','from'=>$from,'to_exclusive'=>$to];
        $params=array_merge([$sbu,$from,$to],$codes);
        $sql="SELECT COALESCE(SUM(net_sales),0) FROM sales_daily_lines WHERE sbu_id=? AND sale_date>=? AND sale_date<? AND customer_code IN (".implode(',',array_fill(0,count($codes),'?')).')';
        if($skus){$sql.=' AND product_group IN ('.implode(',',array_fill(0,count($skus),'?')).')';$params=array_merge($params,$skus);}
        return ['value'=>(float)self::q($sql,$params)->fetchColumn(),'state'=>'Complete','from'=>$from,'to_exclusive'=>$to];
    }
    public static function calculate(int $sbu,array $a,array $all,string $today): array
    {
        $config=json_decode($a['config_json']??'{}',true)?:[];$cohort=$config['cohort']??[];$skus=self::groups($config);
        $windows=CementSheetRoiMath::windows($a['executed_date']);$e=[];
        foreach($windows as $k=>$w)$e[$k]=self::evidence($sbu,$cohort,$skus,$w,$today);
        $flags=$config['flags']??[];$overlap=[];
        foreach($all as $other){
            if($other['id']===$a['id'] || empty($other['config_json']))continue;
            $oc=json_decode($other['config_json'],true)?:[];
            $ow=CementSheetRoiMath::windows($other['executed_date']);
            if($ow['pre3'][0]<$windows['post3'][1] && $ow['post3'][1]>$windows['pre3'][0] && array_intersect($cohort,$oc['cohort']??[]))$overlap[]=$other['activity_code'];
        }
        if($overlap)$flags[]='Overlapping programs: '.implode(', ',$overlap);
        if($e['prior_year']['value']===null)$flags[]='Prior-year comparison not loaded';
        if($e['prior_year_pre']['value']===null)$flags[]='Prior-year baseline not loaded — last year\'s own growth cannot be subtracted, so growth here is not separated from seasonality';
        if(empty($config['participant_links']))$flags[]='Participant-to-customer links not recorded';
        $approved=!empty($a['finance_approved_by']) && ($a['updated_at']??'')<=($a['finance_approved_at']??'');
        if(!$approved)$flags[]='Finance approval required or activity changed after approval';
        $cost=$approved?(float)$a['cost']:null;$margin=$approved?(float)$a['margin']:null;
        $sales=CementSheetRoiMath::returns($e['post3']['value'],$e['pre3']['value'],$margin,$cost);
        $control=null;
        if(!empty($config['controls']) && !empty($config['control_evidence'])) {
            $pre=self::evidence($sbu,$config['controls'],$skus,$windows['pre3'],$today);
            $post=self::evidence($sbu,$config['controls'],$skus,$windows['post3'],$today);
            $adjustment=$pre['value']===null||$post['value']===null?null:($post['value']-$pre['value'])/count($config['controls'])*count($cohort);
            $control=['pre'=>$pre,'post'=>$post,'cohort_size'=>count($config['controls']),'matching_evidence'=>$config['control_evidence'],'expected_change'=>$adjustment];
            if($adjustment!==null && $sales['incremental_sales']!==null)$control+=CementSheetRoiMath::returns($sales['incremental_sales']-$adjustment,0.0,$margin,$cost);
            else $control+=CementSheetRoiMath::returns(null,null,$margin,$cost);
        }
        $primary=$control??$sales;
        $status=!$cohort||!$approved?'Not measurable':($windows['post3'][1]>$today?'Observing':($primary['roi']===null?'Not measurable':'Ready'));
        $confidence=$status!=='Ready'||$flags?'Low':($control?'High':'Medium');
        $months=[];$start=CementSheetRoiMath::date($windows['pre3'][0]);$end=CementSheetRoiMath::date($windows['post3'][1]);
        for($m=$start;$m<$end;$m=$m->modify('+1 month')) {
            $r=[$m->format('Y-m-d'),$m->modify('+1 month')->format('Y-m-d')];
            $ly=[$m->modify('-1 year')->format('Y-m-d'),$m->modify('+1 month')->modify('-1 year')->format('Y-m-d')];
            $months[]=['month'=>$m->format('Y-m'),'current'=>self::evidence($sbu,$cohort,$skus,$r,$today),'prior_year'=>self::evidence($sbu,$cohort,$skus,$ly,$today),'event_month'=>$m->format('Y-m')===substr($a['executed_date'],0,7)];
        }
        // New-to-baseline customers are shown separately, never labelled proven new acquisitions.
        $new=['count'=>null,'post_sales'=>null,'label'=>'No positive sales in the loaded 3-month baseline; not proof of first-ever purchase'];
        if($e['pre3']['value']!==null&&$e['post3']['value']!==null){
            $newCodes=[];
            $params=array_merge([$sbu,$windows['pre3'][0],$windows['pre3'][1]],$cohort);
            $sql="SELECT DISTINCT customer_code FROM sales_daily_lines WHERE sbu_id=? AND sale_date>=? AND sale_date<? AND net_sales>0 AND customer_code IN (".implode(',',array_fill(0,count($cohort),'?')).')';
            if($skus){$sql.=' AND product_group IN ('.implode(',',array_fill(0,count($skus),'?')).')';$params=array_merge($params,$skus);}
            $existing=self::q($sql,$params)->fetchAll(PDO::FETCH_COLUMN);
            $newCodes=array_values(array_diff($cohort,$existing));
            $new['count']=count($newCodes);$new['post_sales']=$newCodes?self::evidence($sbu,$newCodes,$skus,$windows['post3'],$today)['value']:0;
        }
        return ['status'=>$status,'confidence'=>$confidence,'cohort_size'=>count($cohort),'cost'=>$cost,'margin'=>$margin,
            'finance_version'=>$a['finance_version']??null,'finance_approved_by'=>$a['finance_approved_by']??null,'finance_approved_at'=>$a['finance_approved_at']??null,
            'basis'=>$control?'Control adjusted':'3-month average','windows'=>$e,'months'=>$months,'flags'=>$flags,'new_to_baseline'=>$new,
            'uplift30'=>CementSheetRoiMath::uplift($e['post30']['value'],$e['pre30']['value']),
            'uplift3'=>CementSheetRoiMath::uplift($e['post3']['value'],$e['pre3']['value']),
            'yoy'=>CementSheetRoiMath::uplift($e['post3']['value'],$e['prior_year']['value']),
            /* The same like-for-like year-on-year reading the territory tab
               uses: this cohort's growth less its own growth a year earlier
               over the same calendar months. */
            'seasonal'=>CementSheetRoiMath::seasonal($e['pre3']['value'],$e['post3']['value'],$e['prior_year_pre']['value'],$e['prior_year']['value']),
            'unadjusted'=>$sales,'control'=>$control,'primary'=>$primary,
            'interpretation'=>'Observed association, not proof of causation. Controls require credible matching and parallel trends.',
            'formula'=>'Incremental sales = post 3 full months - pre 3 full months; GP = incremental sales × approved margin; ROI = (GP - cost) / cost. Control adjustment subtracts control change per outlet × treatment outlet count.',
            'recommendation'=>$status!=='Ready'?'Review':($confidence==='Low'?'Review':($primary['roi']<0?'Stop / fix':($primary['roi']>=0.5?'Scale':'Repeat')))];
    }
    public static function rebuild(int $sbu): array
    {
        if(PHP_SAPI!=='cli')throw new RuntimeException('CLI only');
        if(!self::q('SELECT GET_LOCK(?,0)',['roi-'.$sbu])->fetchColumn())return ['skipped'=>true];
        try{
            $revision=CementSheetSalesIntegrationService::revision($sbu);$started=date('Y-m-d H:i:s');
            $all=self::q("SELECT a.*,p.config_json,p.cost,p.margin,p.finance_approved_by,p.finance_approved_at,p.finance_version FROM activities a JOIN activity_types t ON t.id=a.activity_type_id AND t.sbu_id=a.sbu_id LEFT JOIN roi_programs p ON p.sbu_id=a.sbu_id AND p.activity_id=a.id WHERE a.sbu_id=? AND a.deleted_at IS NULL AND a.executed_date IS NOT NULL AND a.status IN ('COMPLETED','INSTALLED','PUBLISHED') AND (t.category='ENGAGEMENT' OR LOWER(t.name) LIKE '%seminar%' OR t.code LIKE 'SEM%' OR p.activity_id IS NOT NULL)",[$sbu])->fetchAll();
            foreach($all as $a){
                $r=self::calculate($sbu,$a,$all,date('Y-m-d'));$json=json_encode($r,JSON_THROW_ON_ERROR);
                Database::tx(function()use($sbu,$a,$revision,$r,$json,$started){
                    self::q('INSERT INTO roi_snapshots(sbu_id,activity_id,revision,status,confidence,result_json,calculated_at) VALUES(?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE revision=VALUES(revision),status=VALUES(status),confidence=VALUES(confidence),result_json=VALUES(result_json),calculated_at=VALUES(calculated_at)',[$sbu,$a['id'],$revision,$r['status'],$r['confidence'],$json,$started]);
                    self::q('INSERT INTO roi_history(sbu_id,activity_id,revision,result_json,calculated_at) VALUES(?,?,?,?,?)',[$sbu,$a['id'],$revision,$json,$started]);
                });
            }
            return ['programs'=>count($all),'revision'=>$revision,'changed_during_run'=>CementSheetSalesIntegrationService::revision($sbu)!==$revision];
        }finally{self::q('SELECT RELEASE_LOCK(?)',['roi-'.$sbu]);}
    }
    public static function listing(array $f,bool $export=false): array
    {
        $where=["a.sbu_id=?","a.deleted_at IS NULL","a.executed_date IS NOT NULL","a.status IN ('COMPLETED','INSTALLED','PUBLISHED')","(t.category='ENGAGEMENT' OR LOWER(t.name) LIKE '%seminar%' OR t.code LIKE 'SEM%' OR p.activity_id IS NOT NULL)"];$params=[Sbu::id()];
        $where[]=CementSheetProductLine::sql('a'); /* Cement Sheet / Dura Roof, as the header switch shows */
        $scope=Auth::divisionScope();
        if($scope!==null){$where[]='a.division_id=?';$params[]=$scope;}
        elseif(!empty($f['division_id'])){$where[]='a.division_id=?';$params[]=(int)$f['division_id'];}
        foreach(['from'=>'>=','to'=>'<='] as $k=>$op)if(!empty($f[$k])){$where[]="a.executed_date $op ?";$params[]=CementSheetRoiMath::date($f[$k])->format('Y-m-d');}
        if(!empty($f['type_id'])){$where[]='a.activity_type_id=?';$params[]=(int)$f['type_id'];}
        if(!empty($f['id'])){$where[]='a.id=?';$params[]=(int)$f['id'];}
        // These rows are cached scorecards, never invoice scans. Bound list to avoid unbounded response size.
        $rows=self::q('SELECT a.id,a.activity_code,a.title,a.executed_date,a.updated_at,a.division_id,t.name AS type_name,s.revision,s.result_json,s.calculated_at,COALESCE(v.revision,0) AS current_revision FROM activities a JOIN activity_types t ON t.id=a.activity_type_id AND t.sbu_id=a.sbu_id LEFT JOIN roi_programs p ON p.sbu_id=a.sbu_id AND p.activity_id=a.id LEFT JOIN roi_snapshots s ON s.sbu_id=a.sbu_id AND s.activity_id=a.id LEFT JOIN sales_sync_state v ON v.sbu_id=a.sbu_id WHERE '.implode(' AND ',$where).' ORDER BY a.executed_date DESC,a.id DESC LIMIT 2001',$params)->fetchAll();
        if(count($rows)>2000)throw new InvalidArgumentException('Narrow the date range to at most 2000 programs');
        $items=[];$totals=['programs'=>0,'ready'=>0,'incremental_sales'=>0,'incremental_gp'=>0,'cost'=>0];
        $basis=(string)($f['basis']??'primary');if(!in_array($basis,['primary','unadjusted'],true))throw new InvalidArgumentException('Invalid ROI basis');
        foreach($rows as $row){
            $r=json_decode($row['result_json']??'null',true);
            $fresh=$r && (int)$row['revision']===(int)$row['current_revision'] && $row['updated_at']<=$row['calculated_at'] && $row['calculated_at']>=date('Y-m-d H:i:s',strtotime('-26 hours'));
            if(!$fresh)$r=['status'=>'Not measurable','confidence'=>'Low','flags'=>['Awaiting scheduled recalculation'],'primary'=>[],'unadjusted'=>[]];
            if(!empty($f['status'])&&$r['status']!==$f['status'])continue;
            if(!empty($f['confidence'])&&$r['confidence']!==$f['confidence'])continue;
            $selected=$r[$basis]??[];
            $totals['programs']++;
            if($r['status']==='Ready'){$totals['ready']++;foreach(['incremental_sales','incremental_gp'] as $k)$totals[$k]+=$selected[$k]??0;$totals['cost']+=$r['cost']??0;}
            unset($row['result_json']);
            if(!$export && empty($f['id']))unset($r['months'],$r['windows'],$r['formula']);
            $items[]=$row+['result'=>$r,'selected'=>$selected,'fresh'=>(bool)$fresh];
        }
        $totals['roi']=$totals['cost']>0?($totals['incremental_gp']-$totals['cost'])/$totals['cost']:null;
        $ranking=array_values(array_filter($items,static fn($i)=>$i['result']['status']==='Ready'));
        usort($ranking,static fn($a,$b)=>($b['selected']['incremental_gp']??0)<=>($a['selected']['incremental_gp']??0));
        $ranking=array_map(static fn($i)=>['id'=>$i['id'],'title'=>$i['title'],'activity_code'=>$i['activity_code'],'selected'=>$i['selected'],'recommendation'=>$i['result']['recommendation']??'Review'],array_slice($ranking,0,5));
        $total=count($items);$page=max(1,(int)($f['page']??1));
        if(!$export && empty($f['id']))$items=array_slice($items,($page-1)*50,50);
        return ['items'=>$items,'ranking'=>$ranking,'total'=>$total,'page'=>$page,'has_more'=>$page*50<$total,'totals'=>$totals,'basis'=>$basis,'notice'=>'Totals sum program estimates; overlapping customers may be counted more than once. Not a deduplicated portfolio impact.'];
    }
    public static function detail(int $id): array
    {
        $a=self::activity($id);$data=self::listing(['id'=>$id],true);
        $data['activity']=$a;
        $p=self::q('SELECT * FROM roi_programs WHERE sbu_id=? AND activity_id=?',[Sbu::id(),$id])->fetch();
        if($p){$p['config']=json_decode($p['config_json'],true);unset($p['config_json']);}
        $data['program']=$p?:null;
        $data['decisions']=self::q('SELECT decision,reason,actor_id,created_at FROM roi_decisions WHERE sbu_id=? AND activity_id=? ORDER BY id DESC LIMIT 30',[Sbu::id(),$id])->fetchAll();
        $data['history']=self::q('SELECT id,revision,calculated_at FROM roi_history WHERE sbu_id=? AND activity_id=? ORDER BY id DESC LIMIT 30',[Sbu::id(),$id])->fetchAll();
        return $data;
    }
}