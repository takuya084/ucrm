<?php
namespace Tests\Feature\Billing;
use App\Services\Billing\Nhif\HouseholdWorksheet;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class HouseholdWorksheetTest extends TestCase
{
    public static function examples(): iterable
    {
        foreach (json_decode(file_get_contents(__DIR__.'/../../Fixtures/nhif-household-examples.json'),true,flags:JSON_THROW_ON_ERROR) as $case) {
            yield 'Q&A '.$case[0]=>$case;
        }
    }

    #[DataProvider('examples')]
    public function test_example(int $number,int $result,bool $fee,array $examples): void
    {
        $rows=[];
        foreach ($examples as [$child,$office,$cost,$amount]) {
            $rows[]=compact('child','office','cost','amount')+['state'=>'verified'];
        }
        $qa=HouseholdWorksheet::compare($rows,9300,'qa-example');
        $this->assertSame($result,$qa['result']);
        $this->assertSame($fee,$qa['fee_candidate']);
        $this->assertSame(array_column($examples,4),array_column($qa['rows'],'adjusted'));
        $alternate=HouseholdWorksheet::compare($rows,9300,'same-rank-cost');
        $this->assertSame($number===11?[2000,0,0,7300]:array_column($examples,4),array_column($alternate['rows'],'adjusted'));
        if ($number===1) {
            $rows[1]['cost']=$rows[1]['amount']=0;
            $rows[0]['amount']=0;
            $this->assertSame(2,HouseholdWorksheet::compare($rows,9300,'qa-example')['result']);
            foreach (['unreceived','empty','pending'] as $state) {
                $rows[1]['state']=$state;
                try { HouseholdWorksheet::compare($rows,9300,'qa-example'); $this->fail('Unverified zero'); }
                catch (\DomainException $e) { $this->assertStringContainsString('未受領',$e->getMessage()); }
            }
        }
    }
}
