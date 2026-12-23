<?php

namespace Tests\Feature;

use App\Models\{Role, Shop, ShopMembership, User};
use App\Services\Files\FileScanner;
use App\Services\Imports\ArticoliReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Auth, DB};
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class SupplierCatalogueImportTest extends TestCase {
    use RefreshDatabase;
    private Shop $shop;
    private int $supplier;
    private int $category;
    private array $temp=[];
    private const A='0012345678905';
    private const B='0012345678912';

    protected function setUp(): void {
        parent::setUp();
        $this->app->instance(FileScanner::class,new class implements FileScanner {public function scan($stream):bool{return is_resource($stream);}});
        $this->shop=new Shop(['name'=>'Synthetic catalogue shop']);
        $this->shop->forceFill(['status'=>'active','currency'=>'EUR'])->save();
        $this->login($this->shop,'owner');
        $this->category=$this->postJson('/api/v1/product-categories',['name'=>'Test frames','status'=>'active'])->assertCreated()->json('data.id');
        $this->supplier=$this->postJson('/api/v1/suppliers',['code'=>'CAT','name'=>'Synthetic supplier','kind'=>'supplier','active'=>true])->assertCreated()->json('data.id');
    }
    protected function tearDown():void {
        foreach($this->temp as $path) if(is_file($path)) unlink($path);
        parent::tearDown();
    }
    private function login(Shop $shop,string $role):void {
        Auth::forgetGuards(); $user=User::factory()->create(['password'=>'TestingPassword123!']);
        ShopMembership::create(['shop_id'=>$shop->id,'user_id'=>$user->id,'role_id'=>Role::where('name',$role)->value('id')]);
        $this->postJson('/api/v1/auth/login',['email'=>$user->email,'password'=>'TestingPassword123!'])->assertOk(); Auth::forgetGuards();
    }
    private function url(string $suffix=''):string {return '/api/v1/suppliers/'.$this->supplier.'/catalogue'.$suffix;}
    private function line(string $barcode=self::A,string $colour='BLUE',string $price='00001000',string $retail='00002000',string $group='SUN'):string {
        return '0'.str_pad('TEST001',8).str_pad('59',4).str_pad($colour,6).$barcode.str_pad('Test model',13).str_pad($group,7).str_pad($colour,15).'5915145211'.str_pad('TB',6).$price.$retail.'.';
    }
    private function zip(array $lines,string $date='2026/12/19',string $entry='Articoli.dat',bool $extra=false):string {
        $path=tempnam(sys_get_temp_dir(),'articoli_test_'); $this->temp[]=$path;
        $zip=new ZipArchive; $this->assertTrue($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE));
        $header=str_repeat('0',19).str_repeat(' ',33).$date.str_repeat(' ',37).'.';
        $zip->addFromString($entry,$header."\r\n".implode("\r\n",$lines)."\r\n");
        if($extra) $zip->addFromString('extra.txt','unexpected');
        $zip->close();
        return $path;
    }
    private function upload(string $path,array $options=[]) {
        return $this->post($this->url('/imports/preview'),['file'=>new UploadedFile($path,'articoli.zip','application/zip',null,true)]+$options,['Accept'=>'application/json']);
    }
    private function apply(string $path):array {
        $job=$this->upload($path)->assertOk()->json('data');
        return $this->postJson($this->url('/imports/'.$job['id'].'/commit'))->assertOk()->assertJsonPath('data.status','committed')->json('data');
    }
    private function financialProfile(int $version=0):array {
        return ['version'=>$version,'groups'=>['SUN'=>['category_id'=>$this->category,'warehouse_category'=>'sunglasses']],
            'brands'=>['TB'=>'Test Brand'],'prices'=>['currency'=>'EUR','scale'=>2,'cost_field'=>'A','retail_field'=>'B',
                'cost_vat_basis'=>'net','retail_vat_basis'=>'gross','vat_basis_points'=>2200,'evidence'=>'Synthetic test documented A net, B gross']];
    }
    public function test_periodic_import_links_existing_exact_barcode_and_never_changes_inventory_or_manual_prices():void {
        $product=$this->postJson('/api/v1/products',['name'=>'Local edited frame','sku'=>'TEST-LOCAL','barcode'=>self::A,'brand'=>'Local brand','model'=>'Local model','color'=>'Blue',
            'description'=>'Locally maintained','warehouse_category'=>'sunglasses','category_id'=>$this->category,'price'=>'99.00','cost'=>'12.34','low_stock_threshold'=>0,
            'initial_quantity'=>5,'creation_key'=>(string)Str::uuid()])->assertCreated()->json('data');
        $legacy=$this->postJson('/api/v1/suppliers/'.$this->supplier.'/price-list',['product_id'=>$product['id'],'cost'=>'13.00','active'=>true])->assertCreated()->json('data');
        $before=DB::table('products')->where('id',$product['id'])->first();
        $stock=DB::table('stock_balances')->where('product_id',$product['id'])->first(); $moves=DB::table('stock_movements')->count();
        $file=$this->zip([$this->line(),$this->line(self::B,'RED','00000000')]);
        $begin=$this->upload($file)->assertOk()->assertJsonPath('data.counts.created',2)->assertJsonPath('data.counts.price_exceptions',1)->json('data');
        $this->assertDatabaseCount('supplier_catalogue_items',0);
        $this->assertDatabaseCount('products',1);
        $this->postJson($this->url('/imports/'.$begin['id'].'/commit'))->assertOk();
        $this->postJson($this->url('/imports/'.$begin['id'].'/commit'))->assertOk();
        $this->upload($file)->assertOk()->assertJsonPath('data.id',$begin['id'])->assertJsonPath('data.status','committed');
        $this->getJson($this->url('?search='.self::A))->assertOk()->assertJsonPath('data.0.product_id',$product['id'])->assertJsonPath('data.0.cost_minor',null);
        $this->putJson($this->url('/profile'),$this->financialProfile())->assertOk()->assertJsonPath('data.version',1);
        $this->apply($file);
        $entry=$this->getJson($this->url('?search='.self::A))->assertOk()->assertJsonPath('data.0.version',2)->assertJsonPath('data.0.cost_minor',1000)
            ->assertJsonPath('data.0.retail_price_minor',2000)->assertJsonPath('data.0.brand','Test Brand')->json('data.0');
        $this->getJson($this->url('?link_status=catalogue_only&group=SUN'))->assertOk()->assertJsonPath('total',1)->assertJsonPath('data.0.cost_minor',null);
        $this->assertDatabaseHas('supplier_price_list_items',['id'=>$legacy['id'],'cost_minor'=>1300,'supplier_catalogue_item_id'=>null]);
        // A deliberately catalogue-owned supplier reference follows updates; local product and manual overrides do not.
        DB::table('supplier_price_list_items')->where('id',$legacy['id'])->update(['supplier_catalogue_item_id'=>$entry['id']]);
        $next=$this->zip([$this->line(self::A,'BLUE','00001111','00002500')],'2026/12/20');
        $this->apply($next);
        $this->assertDatabaseCount('supplier_catalogue_items',2); // absent variant retained
        $this->assertDatabaseHas('supplier_price_list_items',['id'=>$legacy['id'],'cost_minor'=>1111]);
        $this->patchJson('/api/v1/suppliers/'.$this->supplier.'/price-list/'.$legacy['id'],['product_id'=>$product['id'],'cost'=>'15.00','active'=>true])->assertOk();
        $this->apply($this->zip([$this->line(self::A,'BLUE','00002222')],'2026/12/21'));
        $this->assertDatabaseHas('supplier_price_list_items',['id'=>$legacy['id'],'cost_minor'=>1500,'supplier_catalogue_item_id'=>null]);
        $this->assertEquals($before,DB::table('products')->where('id',$product['id'])->first());
        $this->assertEquals($stock,DB::table('stock_balances')->where('product_id',$product['id'])->first());
        $this->assertDatabaseCount('products',1); $this->assertDatabaseCount('stock_movements',$moves);
        $this->assertDatabaseCount('supplier_catalogue_import_rows',0);
        $this->getJson($this->url('/imports?status=committed'))->assertOk()->assertJsonPath('total',4);
    }
    public function test_malformed_duplicate_stale_and_identity_conflicts_do_not_commit():void {
        foreach([$this->zip([$this->line()],entry:'../Articoli.dat'),$this->zip([$this->line()],extra:true),
            $this->zip([substr($this->line(),0,99)]),$this->zip([$this->line('0012345678904')])] as $bad) {
            $this->upload($bad)->assertUnprocessable();
        }
        $duplicate=$this->upload($this->zip([$this->line(),$this->line()]))->assertOk()->assertJsonPath('data.counts.conflicts',1)->json('data.id');
        $this->postJson($this->url('/imports/'.$duplicate.'/commit'))->assertConflict();
        $valid=$this->zip([$this->line()]);
        $stale=$this->upload($valid)->assertOk()->json('data.id');
        $this->putJson($this->url('/profile'),$this->financialProfile())->assertOk();
        $this->postJson($this->url('/imports/'.$stale.'/commit'))->assertConflict();
        $this->apply($valid);
        $badIdentity=$this->upload($this->zip([$this->line(self::B,'BLUE')],'2026/12/20'))->assertOk()->assertJsonPath('data.counts.conflicts',1)->json('data.id');
        $this->postJson($this->url('/imports/'.$badIdentity.'/commit'))->assertConflict();
        $older=$this->upload($this->zip([$this->line(self::A,'BLUE','00001111')],'2026/12/18'))->assertOk()->assertJsonPath('data.counts.conflicts',1)->json('data.id');
        $this->postJson($this->url('/imports/'.$older.'/commit'))->assertConflict();
        $this->assertDatabaseCount('supplier_catalogue_items',1);
        $this->assertDatabaseCount('products',0); $this->assertDatabaseCount('stock_balances',0); $this->assertDatabaseCount('stock_movements',0);
    }
    public function test_operator_and_tenant_boundaries():void {
        $this->putJson($this->url('/profile'),$this->financialProfile())->assertOk();
        $job=$this->apply($this->zip([$this->line()]));
        $this->login($this->shop,'operator_warehouse');
        $response=$this->getJson($this->url())->assertOk()->json('data.0');
        $this->assertArrayNotHasKey('cost_minor',$response); $this->assertArrayNotHasKey('price_a_raw',$response); $this->assertArrayNotHasKey('raw_fields',$response);
        $this->getJson($this->url('/profile'))->assertForbidden();
        $this->getJson($this->url('/imports'))->assertForbidden();
        $this->postJson($this->url('/imports/'.$job['id'].'/commit'))->assertForbidden();
        $other=new Shop(['name'=>'Other store']); $other->forceFill(['status'=>'active','currency'=>'EUR'])->save();
        $this->login($other,'owner');
        $this->getJson($this->url())->assertNotFound();
        $this->getJson($this->url('/imports/'.$job['id']))->assertNotFound();
    }
    public function test_category_tabs_and_skip_price_policy_are_frozen_non_destructive_and_idempotent():void {
        $this->putJson($this->url('/profile'),$this->financialProfile())->assertOk();
        $this->apply($this->zip([$this->line()]));
        $updated=$this->zip([$this->line(self::A,'BLUE','00001111','00003333'),$this->line(self::B,'RED','00004444','00005555','OPTICAL')],'2026/12/20');
        $preview=$this->upload($updated,['skip_purchase_prices'=>'1','skip_retail_prices'=>'1'])->assertOk()
            ->assertJsonPath('data.skip_purchase_prices',true)->assertJsonPath('data.skip_retail_prices',true)->json('data');
        $this->assertDatabaseHas('supplier_catalogue_items',['barcode'=>self::A,'cost_minor'=>1000,'retail_price_minor'=>2000]);
        $this->postJson($this->url('/imports/'.$preview['id'].'/commit'))->assertOk();
        $this->postJson($this->url('/imports/'.$preview['id'].'/commit'))->assertOk();
        $this->upload($updated,['skip_purchase_prices'=>'1','skip_retail_prices'=>'1'])->assertOk()->assertJsonPath('data.id',$preview['id']);
        $this->assertDatabaseHas('supplier_catalogue_items',['barcode'=>self::A,'cost_minor'=>1000,'retail_price_minor'=>2000,'price_a_raw'=>'00001111','price_b_raw'=>'00003333']);
        $this->assertDatabaseHas('supplier_catalogue_items',['barcode'=>self::B,'cost_minor'=>null,'retail_price_minor'=>null]);
        $this->getJson($this->url('?warehouse_categories[]=sunglasses'))->assertOk()->assertJsonPath('total',1)->assertJsonPath('data.0.barcode',self::A);
        $this->getJson($this->url('?warehouse_categories[]=optical_frames'))->assertOk()->assertJsonPath('total',1)->assertJsonPath('data.0.barcode',self::B);
        $this->getJson($this->url('?warehouse_categories[]=contact_lenses'))->assertOk()->assertJsonPath('total',0);
        $this->getJson($this->url('?warehouse_categories[]=unknown'))->assertUnprocessable();
        $this->upload($updated,['skip_purchase_prices'=>'not_boolean'])->assertUnprocessable();
        $applied=$this->apply($updated); // same source with explicit normal import is a distinct import policy
        $this->assertNotSame($preview['id'],$applied['id']);
        $this->assertDatabaseHas('supplier_catalogue_items',['barcode'=>self::A,'cost_minor'=>1111,'retail_price_minor'=>3333]);
        $this->assertDatabaseHas('supplier_catalogue_items',['barcode'=>self::B,'cost_minor'=>4444,'retail_price_minor'=>5555]);
        $profile=$this->financialProfile(1);$profile['prices']['vat_basis_points']=400;
        $this->putJson($this->url('/profile'),$profile)->assertOk();
        $conflict=$this->upload($updated,['skip_purchase_prices'=>'1'])->assertOk()->assertJsonPath('data.counts.conflicts',2)->json('data.id');
        $this->postJson($this->url('/imports/'.$conflict.'/commit'))->assertConflict();
        $this->assertDatabaseCount('supplier_catalogue_items',2);
        $this->assertDatabaseCount('products',0);$this->assertDatabaseCount('stock_balances',0);$this->assertDatabaseCount('stock_movements',0);
    }
    public function test_original_articoli_workload_when_attachment_available():void {
        $path=getenv('ARTICOLI_SAMPLE');
        if(!$path || !is_file($path)) $this->markTestSkipped('Original supplier attachment is only used in an isolated local test.');
        $reader=new ArticoliReader; $count=0; $zero=0; $keys=$barcodes=[];
        foreach($reader->read($path) as $number=>$row) {
            if($number===1){$this->assertSame('2026-12-19',$row['source_date']); continue;}
            $count++; $keys[$row['source_key']]=true; $barcodes[$row['barcode']]=true;
            if((int)$row['price_a_raw']===0||(int)$row['price_b_raw']===0)$zero++;
        }
        $this->assertSame(26787,$count); $this->assertCount(26787,$keys); $this->assertCount(26787,$barcodes); $this->assertSame(4,$zero);
        $profile=$this->financialProfile();
        $profile['prices']=null;
        foreach(\App\Services\Imports\SupplierCatalogue::GROUPS as $group=>$category) $profile['groups'][$group]=['warehouse_category'=>$category,'category_id'=>$this->category];
        $this->putJson($this->url('/profile'),$profile)->assertOk();
        $preview=$this->upload($path)->assertOk()->assertJsonPath('data.counts.total',26787)->assertJsonPath('data.counts.created',26787)
            ->assertJsonPath('data.counts.conflicts',0)->assertJsonPath('data.counts.price_exceptions',4)->json('data');
        $this->postJson($this->url('/imports/'.$preview['id'].'/commit'))->assertOk()->assertJsonPath('data.status','committed');
        $this->getJson($this->url())->assertOk()->assertJsonPath('summary.total',26787)->assertJsonCount(100,'data');
        $this->assertDatabaseCount('products',0); $this->assertDatabaseCount('stock_balances',0); $this->assertDatabaseCount('stock_movements',0);
        $this->assertDatabaseCount('supplier_catalogue_items',26787); $this->assertDatabaseCount('supplier_catalogue_import_rows',0);
    }
}
