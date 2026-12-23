<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Catalog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use RefreshDatabase;

    public function test_matching_and_rollback_on_incomplete_xml(): void
    {
        $catalog = app(Catalog::class);
        $url = DB::table('wms_settings')->value('catalog_url');
        $file = tempnam(sys_get_temp_dir(), 'catalog-test');
        $xml = '<tovary><tovar><Code>000123</Code><CodeIM>123</CodeIM><name>Велосипед</name>'
            .'<vendorCode>AB</vendorCode><Barcode> 001234 </Barcode><Image>http://marsgroup.ru/photo.jpg</Image></tovar>'
            .'<tovar><Code>000124</Code><CodeIM>124</CodeIM><name>Самокат</name><vendorCode>AB</vendorCode></tovar></tovary>';
        try {
            file_put_contents($file, $xml);
            $this->assertSame(2, $catalog->import($file, $url));
            $products = $catalog->enrich([['article' => '123'], ['article' => 'AB'], ['article' => '000124', 'oneName' => 'Вручную']]);
            $this->assertSame('AB', $products[0]['oneArticle']);
            $this->assertSame('Велосипед', $products[0]['oneName']);
            $this->assertSame('001234', $products[0]['barcode']);
            $this->assertSame('https://marsgroup.ru/photo.jpg', $products[0]['photo']);
            $this->assertArrayNotHasKey('oneName', $products[1]);
            $this->assertSame('Вручную', $products[2]['oneName']);
            file_put_contents($file, '<tovary><tovar>');
            try {
                $catalog->import($file, $url);
                $this->fail('Повреждённый XML принят');
            } catch (\RuntimeException $error) {
                $this->assertDatabaseCount('catalog_products', 2);
            }
        } finally {
            unlink($file);
        }
    }

    public function test_catalog_url_can_be_changed_independently_of_test_mode(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'manager']));
        $this->putJson('/wms/catalog', ['catalog_url' => 'file:///local.xml'])->assertUnprocessable();
        $url = 'https://marsgroup.ru/wiki/new.xml';
        $this->putJson('/wms/catalog', ['catalog_url' => $url])->assertOk();
        $this->getJson('/wms/workspace')->assertJsonPath('catalog.catalog_url', $url)->assertJsonPath('test_mode', true);
    }
}
