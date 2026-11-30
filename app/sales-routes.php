<?php
// Included after login and CSRF checks in api.php.
Auth::requireRoles(['ADMIN','DIVISION','VIEWER']);
if((Auth::user()['role_code']??'')==='DIVISION' && !Auth::divisionScope())Response::error('Your account needs a division assignment',403);
if($path==='roi' && $method==='GET')Response::ok(RoiService::listing($_GET));
/* Contribution margin register: Finance's monthly unit economics. Everyone reads; admins write. */
if(($segments[0]??'')==='roi' && ($segments[1]??'')==='margins'){
 if($method==='GET' && count($segments)===2)Response::ok(MarginService::listing());
 if($method==='POST' && count($segments)===2){MarginService::save(json_body());Response::ok(MarginService::listing());}
 if($method==='POST' && ($segments[2]??'')==='paste'){$b=json_body();Response::ok(MarginService::paste((string)($b['text']??''),(string)($b['source']??''),(string)($b['unit']??'MT'))+MarginService::listing());}
 if($method==='DELETE' && isset($segments[2])){MarginService::delete((string)$segments[2]);Response::ok(MarginService::listing());}
 Response::error('Unknown margin route',404);
}
/* Territory sales impact: live, from monthly sums of the mapped bases. */
if(($segments[0]??'')==='roi' && ($segments[1]??'')==='territory' && $method==='GET'){
 $sub=$segments[2]??'';
 if($sub==='')Response::ok(TerritoryRoiService::listing($_GET));
 if($sub==='trend')Response::ok(TerritoryRoiService::territoryTrend($_GET));
 if($sub==='export'){
  $data=TerritoryRoiService::listing($_GET,true);
  TerritoryRoiService::sendWorkbook(TerritoryRoiService::EXPORT_HEADERS,TerritoryRoiService::exportRows($data),json_encode(['filters'=>$_GET,'totals'=>$data['totals'],'notice'=>$data['notice']],JSON_UNESCAPED_UNICODE),'territory-roi');exit;
 }
 if(ctype_digit($sub)){
  /* Every figure with the formula and arithmetic behind it. */
  if(($segments[3]??'')==='proof')Response::ok(TerritoryRoiService::proof((int)$sub,$_GET));
  if(($segments[3]??'')==='proof-export'){
   $p=TerritoryRoiService::proof((int)$sub,$_GET);
   TerritoryRoiService::sendWorkbook(TerritoryRoiService::PROOF_HEADERS,TerritoryRoiService::proofRows($p),json_encode(['program'=>$p['item']['activity_code'],'filters'=>$_GET,'rules'=>$p['rules']],JSON_UNESCAPED_UNICODE),'calculation-proof');exit;
  }
  Response::ok(TerritoryRoiService::detail((int)$sub,$_GET));
 }
}
if($path==='roi/export' && $method==='GET'){
 $data=RoiService::listing($_GET,true);$rows=[];
 foreach($data['items'] as $i){$r=$i['result'];$m=$i['selected'];$rows[]=[$i['activity_code'],$i['title'],$i['executed_date'],$i['type_name'],$r['status'],$r['confidence'],$r['cohort_size']??null,$r['cost']??null,$r['uplift30']??null,$r['uplift3']??null,$r['yoy']??null,$m['incremental_sales']??null,$m['incremental_gp']??null,$m['roi']??null,$m['roas']??null,$i['calculated_at'],implode('; ',$r['flags']??[])];}
 header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');header('Content-Disposition: attachment; filename="roi-scorecards.xlsx"');
 echo XlsxWriter::report(['Program','Title','Executed','Type','Readiness','Confidence','Cohort size','Approved cost BDT','30-day uplift (fraction)','3M uplift (fraction)','YoY (fraction)','Incremental sales BDT','Incremental GP BDT','ROI (fraction)','Incremental ROAS','Calculated','Flags'],$rows,json_encode(['filters'=>$_GET,'totals'=>$data['totals'],'basis'=>$data['basis'],'notice'=>$data['notice']],JSON_UNESCAPED_UNICODE));exit;
}
if(($segments[0]??'')==='roi' && ctype_digit($segments[1]??'')){
 $id=(int)$segments[1];$action=$segments[2]??'';
 if($method==='GET' && $action==='')Response::ok(RoiService::detail($id));
 if($method==='POST'){
  $body=json_body();
  if($action==='cohort'){RoiService::save($id,$body);Response::ok();}
  if($action==='approve'){RoiService::approve($id,$body);Response::ok();}
  if($action==='decision'){RoiService::decide($id,$body);Response::ok();}
 }
 if($method==='GET' && $action==='sales'){
  $detail=RoiService::detail($id);$config=$detail['program']['config']??[];$codes=$config['cohort']??[];$groups=RoiService::groups($config);
  $period=(string)($_GET['period']??'post3');$win=RoiMath::windows($detail['activity']['executed_date']);
  if(!isset($win[$period]))throw new InvalidArgumentException('Invalid period');
  if(!$codes)Response::ok(['items'=>[]]);
  [$from,$to]=$win[$period];$params=array_merge([Sbu::id(),$from,$to],$codes);
  $sql='SELECT sale_date,team,sales_head,dsm,asm,base,customer_code,customer_name,customer_type,product_group,net_sales,source FROM sales_daily_lines WHERE sbu_id=? AND sale_date>=? AND sale_date<? AND customer_code IN ('.implode(',',array_fill(0,count($codes),'?')).')';
  if($groups){$sql.=' AND product_group IN ('.implode(',',array_fill(0,count($groups),'?')).')';$params=array_merge($params,$groups);}
  $offset=min(100000,max(0,(int)($_GET['offset']??0)));
  $rows=SalesIntegrationService::query($sql.' ORDER BY sale_date,customer_code,product_group LIMIT 101 OFFSET '.$offset,$params)->fetchAll();
  Response::ok(['items'=>array_slice($rows,0,100),'has_more'=>count($rows)>100,'offset'=>$offset]);
 }
}
if(($segments[0]??'')==='sales-integration'){
 if($method==='GET' && $path==='sales-integration/keys')Response::ok(['items'=>SalesFeedService::keys()]);
 if($method==='GET' && $path==='sales-integration/status')Response::ok(SalesIntegrationService::status());
 if($method==='POST' && $path==='sales-integration/coverage'){SalesIntegrationService::certify(json_body());Response::ok();}
 if($method==='POST' && in_array($path,['sales-integration/sales','sales-integration/invoices'],true)){
  $data=json_body();
  $result=SalesIntegrationService::ingest(Sbu::id(),(string)($data['source']??''),is_array($data['rows']??null)?$data['rows']:[],isset($data['upload_id'])?(string)$data['upload_id']:null,isset($data['batch_no'])?(int)$data['batch_no']:null);
  Audit::log('SALES_DAILY_IMPORT','sales',null,$result);Response::ok($result);
 }
}
if(($segments[0]??'')==='sales-daily'){
  /* Daily sales ledger: the Sales Data page and the dashboard. Reads for every role on this route; mapping for admins. */
  if($method==='GET' && $path==='sales-daily/overview')Response::ok(DailySalesService::overview($_GET));
  if($method==='GET' && $path==='sales-daily/options')Response::ok(DailySalesService::options());
  if($method==='GET' && $path==='sales-daily/teams')Response::ok(DailySalesService::teams($_GET));
  if($method==='GET' && $path==='sales-daily/dashboard'){
    header('Cache-Control: public, max-age=120, stale-while-revalidate=60');
    Response::ok(DailySalesService::dashboard($_GET));
  }
 if($method==='GET' && $path==='sales-daily/export')DailySalesService::exportCsv($_GET);
 if($method==='GET' && $path==='sales-daily/bases'){Response::ok(['items'=>DailySalesService::bases()]);}
 if($method==='POST' && $path==='sales-daily/bases/map'){
  $b=json_body();
  Response::ok(DailySalesService::mapBase((string)($b['base']??''),!empty($b['territory_id'])?(int)$b['territory_id']:null,!empty($b['division_id'])?(int)$b['division_id']:null,'MANUAL',!empty($b['create_territory'])));
 }
 if($method==='POST' && $path==='sales-daily/bases/auto-map'){Response::ok(DailySalesService::autoMap());}
 if($method==='POST' && $path==='sales-daily/bases/relink'){Response::ok(DailySalesService::relinkBases());}
}
Response::error('Unknown sales or ROI route',404);