<?php
declare(strict_types=1);

/*
 * Anwar Cement Sheet's own copy of SalesPullService.
 *
 * One of four. The same class exists under app/Units/Cement,
 * app/Units/CementSheet and app/Units/Ispat, and the shared original
 * is still at app/app/Domain\Sales\SalesPullService.php. They were identical the day this
 * was generated and are expected to diverge: this is the file to edit
 * to change how Anwar Cement Sheet behaves, and editing it cannot affect
 * another unit.
 *
 * Nothing calls CementSheetSalesPullService by name. The autoloader loads it for a
 * Anwar Cement Sheet session and aliases it to SalesPullService, so every existing
 * call site reaches this copy unchanged -- see the autoloader note in
 * app/bootstrap.php and docs/structure.md.
 *
 * The cost is the obvious one: a fault in logic all four units share
 * has to be fixed here and in the other three. Check the siblings
 * before assuming a fix is finished.
 */
/** CLI-only, fixed-origin pull. Source response mappings must be verified before normalisation. */
final class CementSheetSalesPullService
{
    public const ENDPOINTS=['visit_logs','hierarchy','memo_value','dealers','retailers','sales_heads','dsms','asms','bases','item_info','staff_kpi','today_kpi','mtd_kpi','last_month_kpi','lowest_performers','lowest_performers_today','money_receipts'];
    public static function at(array $data,string $path): mixed
    {
        if($path==='') return $data;
        $v=$data;
        foreach(explode('.',$path) as $p) { if(!is_array($v) || !array_key_exists($p,$v)) throw new InvalidArgumentException('Response mapping path missing: '.$path); $v=$v[$p]; }
        return $v;
    }
    private static function fetch(string $endpoint,array $query,array $config): array
    {
        if(!in_array($endpoint,self::ENDPOINTS,true)) throw new InvalidArgumentException('Endpoint not allowed');
        if(!function_exists('curl_init')) throw new RuntimeException('Enable PHP cURL');
        $headers=['Accept: application/json'];
        $token=(string)($config['bearer_token']??'');
        if(strpbrk($token,"\r\n")!==false) throw new InvalidArgumentException('Invalid token');
        if($token!=='') $headers[]='Authorization: Bearer '.$token;
        $url='https://a1polymer.net/api.js/'.$endpoint.($query?'?'.http_build_query($query):'');
        $h=curl_init($url);$body='';
        curl_setopt_array($h,[CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>25,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_HTTPHEADER=>$headers,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,
            CURLOPT_WRITEFUNCTION=>static function($h,$chunk)use(&$body){ if(strlen($body)+strlen($chunk)>32*1024*1024)return 0;$body.=$chunk;return strlen($chunk); }]);
        $ok=curl_exec($h);$status=curl_getinfo($h,CURLINFO_HTTP_CODE);curl_close($h);
        if($ok===false || $status!==200) throw new RuntimeException('Source fetch failed (HTTP '.$status.'); previous data retained');
        $data=json_decode($body,true,512,JSON_THROW_ON_ERROR);
        if(!is_array($data)) throw new RuntimeException('Expected JSON object or array');
        return $data;
    }
    public static function run(array $config): array
    {
        if(PHP_SAPI!=='cli') throw new RuntimeException('Scheduled sync must run from CLI');
        $sbu=(int)($config['sbu_id']??0);
        if(!CementSheetSalesIntegrationService::query("SELECT id FROM sbu WHERE id=? AND status='ACTIVE'",[$sbu])->fetchColumn())throw new InvalidArgumentException('Select an active business unit');
        $lock=CementSheetSalesIntegrationService::query('SELECT GET_LOCK(?,0)',['sales-pull-'.$sbu])->fetchColumn();
        if(!$lock) return ['skipped'=>'Another sync is running'];
        $out=[];
        try {
            foreach($config['endpoints']??[] as $endpoint=>$spec) {
                if(empty($spec['enabled']))continue;
                CementSheetSalesIntegrationService::query("INSERT INTO sales_sync_runs(sbu_id,endpoint,status,started_at) VALUES(?,?,'RUNNING',NOW())",[$sbu,$endpoint]);
                $id=(int)Database::pdo()->lastInsertId();$count=0;
                try {
                    $maxPages=(int)($spec['max_pages']??100);$query=$spec['query']??[];
                    foreach($query as &$v) { if($v==='@today')$v=date('Y-m-d');elseif($v==='@15days')$v=date('Y-m-d',strtotime('-14 days')); } unset($v);
                    for($page=1;$page<=$maxPages;$page++) {
                        if(!empty($spec['page_parameter']))$query[$spec['page_parameter']]=$page;
                        $data=self::fetch($endpoint,$query,$config);
                        $rows=self::at($data,(string)($spec['rows_path']??'data'));
                        if(!is_array($rows) || !array_is_list($rows))throw new RuntimeException('rows_path must identify a JSON list');
                        foreach($rows as $row) {
                            if(!is_array($row))throw new RuntimeException('Source row must be an object');
                            $raw=json_encode($row,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                            $key=empty($spec['id_path'])?hash('sha256',$raw):hash('sha256',(string)self::at($row,$spec['id_path']));
                            CementSheetSalesIntegrationService::query('INSERT INTO sales_source_rows(sbu_id,endpoint,row_key,payload) VALUES(?,?,?,?) ON DUPLICATE KEY UPDATE payload=VALUES(payload),received_at=NOW()',[$sbu,$endpoint,$key,$raw]);
                        }
                        if(!empty($spec['verified_mapping']) && !empty($spec['entity'])) {
                            $mapped=[];
                            foreach($rows as $row) {
                                $r=$spec['constants']??[];
                                foreach($spec['fields']??[] as $to=>$from)$r[$to]=self::at($row,$from);
                                $mapped[]=$r;
                            }
                            foreach(array_chunk($mapped,1000) as $chunk) {
                                if($spec['entity']==='invoices') CementSheetSalesIntegrationService::ingestInvoices($sbu,(string)($config['invoice_source']??'aopl'),$chunk);
                                else { $result=CementSheetSalesFeedService::ingestFromCli($sbu,$spec['entity'],$chunk); if($result['rejected'])throw new RuntimeException('Normalisation rejected '.$result['rejected'].' rows; check mapping. Earlier accepted rows are retained.'); }
                            }
                        }
                        $count+=count($rows);
                        if(empty($spec['page_parameter'])) break;
                        if(empty($spec['has_more_path']))throw new RuntimeException('Paged feeds require has_more_path');
                        $more=self::at($data,$spec['has_more_path']);
                        if(!is_bool($more))throw new RuntimeException('has_more_path must be boolean');
                        if(!$more)break;
                        if($page===$maxPages)throw new RuntimeException('Page limit reached; source remains incomplete');
                    }
                    $state=empty($spec['verified_mapping'])?'STAGED':'SUCCESS';
                    CementSheetSalesIntegrationService::query('UPDATE sales_sync_runs SET status=?,row_count=?,finished_at=NOW() WHERE id=?',[$state,$count,$id]);
                    $out[$endpoint]=['status'=>$state,'rows'=>$count];
                }catch(Throwable $e){
                    CementSheetSalesIntegrationService::query("UPDATE sales_sync_runs SET status='FAILED',row_count=?,message=?,finished_at=NOW() WHERE id=?",[$count,substr($e->getMessage(),0,255),$id]);
                    $out[$endpoint]=['status'=>'FAILED','message'=>$e->getMessage()];
                }
            }
        }finally{CementSheetSalesIntegrationService::query('SELECT RELEASE_LOCK(?)',['sales-pull-'.$sbu]);}
        return $out;
    }
}