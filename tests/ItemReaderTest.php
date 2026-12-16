<?php declare(strict_types=1);
use PHPUnit\Framework\TestCase;
use \AccelaSearch\ProductMapper\DataMapper\Sql\Connection;
use \AccelaSearch\ProductMapper\DataMapper\Sql\ItemGetTypeVisitor;
use \AccelaSearch\ProductMapper\DataMapper\Sql\ItemReader;

final class ItemReaderTest extends TestCase {
    private $cycles = [];

    public function testProductChildOfItselfIsReadWithoutThatLink() {
        $item = $this->reader([413 => [413, 7], 7 => []])->read(413);
        $this->assertSame([7], $this->childrenOf($item));
        $this->assertSame([[413, 413]], $this->cycles);
    }

    public function testParentOfProductInCycleIsKept() {
        $item = $this->reader([3886 => [413, 7], 413 => [413], 7 => []])->read(3886);
        $this->assertSame([413, 7], $this->childrenOf($item));
        $this->assertSame([], $this->childrenOf($item->getVariantsAsArray()[0]));
        $this->assertSame([[3886, 413, 413]], $this->cycles);
    }

    public function testLongerCycle() {
        $item = $this->reader([1 => [2], 2 => [3], 3 => [1]])->read(1);
        $this->assertSame([2], $this->childrenOf($item));
        $this->assertSame([[1, 2, 3, 1]], $this->cycles);
    }

    public function testChildSharedByTwoParentsIsNotACycle() {
        $item = $this->reader([1 => [2, 3], 2 => [4], 3 => [4], 4 => []])->read(1);
        foreach ($item->getVariantsAsArray() as $variant) {
            $this->assertSame([4], $this->childrenOf($variant));
        }
        $this->assertSame([], $this->cycles);
    }

    public function testFailedReadDoesNotAffectTheNextOne() {
        // 9 does not exist: reading 1 fails while 1 is open
        $reader = $this->reader([1 => [9], 2 => [1]]);
        for ($i = 0; $i < 2; $i++) {
            try {
                $reader->read($i + 1);
                $this->fail('Missing child not reported');
            } catch (OutOfBoundsException $exception) {
                $this->assertSame('No item with identifier 9.', $exception->getMessage());
            }
        }
        $this->assertSame([], $this->cycles);
    }

    public function testCallbackIsOptional() {
        $item = ItemReader::fromConnection($this->connection([1 => [1]]))->read(1);
        $this->assertSame([], $this->childrenOf($item));
    }

    private function childrenOf($item): array {
        return array_map(function ($child) {
            return (int) $child->getIdentifier();
        }, $item->getVariantsAsArray());
    }

    private function reader(array $children): ItemReader {
        return ItemReader::fromConnection($this->connection($children), function (array $identifiers) {
            $this->cycles[] = $identifiers;
        });
    }

    /** A collector of configurable products only: identifier => children. */
    private function connection(array $children): Connection {
        $dbh = $this->createMock(PDO::class);
        $dbh->method('prepare')->willReturnCallback(function (string $query) use ($children) {
            $rows = [];
            $sth = $this->createMock(PDOStatement::class);
            $sth->method('execute')->willReturnCallback(function (?array $parameters = null) use ($query, $children, &$rows) {
                $id = $parameters[':identifier'] ?? null;
                $rows = [];
                if (strpos($query, 'FROM products_children') !== false) {
                    foreach ($children[$id] as $child) {
                        $rows[] = ['productid' => (string) $child];
                    }
                } elseif (strpos($query, 'FROM products WHERE') !== false && isset($children[$id])) {
                    $rows[] = ['id' => (string) $id, 'sku' => 'sku-' . $id, 'typeid' => ItemGetTypeVisitor::CONFIGURABLE, 'externalid' => null, 'externalidstr' => 'ext-' . $id, 'url' => 'url'];
                }
                return true;
            });
            $sth->method('fetch')->willReturnCallback(function () use (&$rows) {
                return array_shift($rows) ?? false;
            });
            return $sth;
        });
        return new Connection($dbh, 1);
    }
}
