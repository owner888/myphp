<?php

// The state of examples/quarry: what is chosen, the demo schema tree and the
// generated rows of its tables. The view reads it and calls its actions.
declare(strict_types=1);

/** The client's state: what is chosen, what the tree and grids show, the AI conversation. */
final class Quarry
{
    public const ROWS = 300; // the rows every grid holds

    public string $sidebarTab = 'items'; // items | queries | history
    public string $query = ''; // the tree's search field
    /** @var array<string, bool> the tree's collapsed groups */
    public array $collapsed = [];
    public string $table = 'orders'; // the table whose grid shows, and its tab
    public string $gridMode = 'data'; // data | structure
    public int $cursorRow = 5; // the row under the cursor, its cell in ordered_at
    public bool $sidebarVisible = true;
    public bool $aiVisible = true;
    public string $draft = ''; // what is typed into the AI field
    /** @var list<string> questions asked in this session, shown under the conversation */
    public array $asked = [];
    public ?\MyPHP\Window $window = null;

    /** @var array<string, list<array<string, string>>> the rows of a table, made once */
    private array $data = [];
    /** @var array<string, list<array{name: string, type: string}>> the columns of a table */
    private array $schema = [];

    public const FIRST = 'ordered_at'; // the grid's cursor cell column

    public function __construct()
    {
        $this->schema = [
            'categories' => [['name' => 'id', 'type' => 'INT'], ['name' => 'name', 'type' => 'VARCHAR']],
            'customers' => [
                ['name' => 'id', 'type' => 'INT'],
                ['name' => 'name', 'type' => 'VARCHAR'],
                ['name' => 'email', 'type' => 'VARCHAR'],
                ['name' => 'city', 'type' => 'VARCHAR'],
                ['name' => 'country', 'type' => 'VARCHAR'],
            ],
            'employees' => [
                ['name' => 'id', 'type' => 'INT'],
                ['name' => 'first_name', 'type' => 'VARCHAR'],
                ['name' => 'last_name', 'type' => 'VARCHAR'],
                ['name' => 'title', 'type' => 'VARCHAR'],
            ],
            'order_items' => [
                ['name' => 'id', 'type' => 'INT'],
                ['name' => 'order_id', 'type' => 'INT'],
                ['name' => 'product_id', 'type' => 'INT'],
                ['name' => 'quantity', 'type' => 'INT'],
                ['name' => 'unit_price', 'type' => 'DECIMAL'],
            ],
            'orders' => [
                ['name' => 'id', 'type' => 'INT'],
                ['name' => 'customer_id', 'type' => 'INT'],
                ['name' => 'employee_id', 'type' => 'INT'],
                ['name' => 'status', 'type' => 'VARCHAR'],
                ['name' => 'ordered_at', 'type' => 'DATETIME'],
                ['name' => 'shipped_at', 'type' => 'DATETIME'],
            ],
            'products' => [
                ['name' => 'id', 'type' => 'INT'],
                ['name' => 'name', 'type' => 'VARCHAR'],
                ['name' => 'price', 'type' => 'DECIMAL'],
                ['name' => 'stock', 'type' => 'INT'],
            ],
            'reviews' => [
                ['name' => 'id', 'type' => 'INT'],
                ['name' => 'product_id', 'type' => 'INT'],
                ['name' => 'rating', 'type' => 'INT'],
                ['name' => 'comment', 'type' => 'VARCHAR'],
                ['name' => 'created_at', 'type' => 'DATETIME'],
            ],
            'customer_order_summary' => [
                ['name' => 'customer_id', 'type' => 'INT'],
                ['name' => 'orders', 'type' => 'INT'],
                ['name' => 'lifetime', 'type' => 'DECIMAL'],
            ],
            'product_ratings' => [
                ['name' => 'product_id', 'type' => 'INT'],
                ['name' => 'avg_rating', 'type' => 'DECIMAL'],
                ['name' => 'ratings_count', 'type' => 'INT'],
            ],
            'order_count' => [['name' => 'definition', 'type' => 'SQL']],
            'top_customers' => [['name' => 'definition', 'type' => 'SQL']],
        ];
    }

    /** The table's rows, generated the same every run: its name seeds it. */
    public function rows(string $table): array
    {
        return $this->data[$table] ??= $this->generate($table);
    }

    /** @return list<array{name: string, type: string}> */
    public function columns(string $table): array
    {
        return $this->schema[$table];
    }

    public function select(string $table): void
    {
        $this->table = $table;
        $this->gridMode = 'data';
        $this->cursorRow = 0;
    }

    public function toggle(string $group): void
    {
        $this->collapsed[$group] = !($this->collapsed[$group] ?? false);
    }

    public function isCollapsed(string $group): bool
    {
        return $this->collapsed[$group] ?? false;
    }

    /** The tree's groups, filtered by the search field. @return array<string, list<array{name: string, kind: string}>> */
    public function tree(): array
    {
        $groups = [
            'Tables' => [
                ['name' => 'categories', 'kind' => 'table'],
                ['name' => 'customers', 'kind' => 'table'],
                ['name' => 'employees', 'kind' => 'table'],
                ['name' => 'order_items', 'kind' => 'table'],
                ['name' => 'orders', 'kind' => 'table'],
                ['name' => 'products', 'kind' => 'table'],
                ['name' => 'reviews', 'kind' => 'table'],
            ],
            'Views' => [
                ['name' => 'customer_order_summary', 'kind' => 'view'],
                ['name' => 'product_ratings', 'kind' => 'view'],
            ],
            'Functions' => [['name' => 'order_count', 'kind' => 'function']],
            'Procedures' => [['name' => 'top_customers', 'kind' => 'procedure']],
        ];
        $q = trim($this->query);
        if ($q !== '') {
            foreach ($groups as $g => $items) {
                $groups[$g] = array_values(array_filter($items, static fn(array $i): bool => str_contains(
                    $i['name'],
                    $q,
                )));
            }
            $groups = array_filter($groups, static fn(array $items): bool => $items !== []);
        }
        return $groups;
    }

    /** The generated rows of one table. @return list<array<string, string>> */
    private function generate(string $table): array
    {
        if ($table === 'order_count' || $table === 'top_customers') {
            $sql = $table === 'order_count'
                ? "CREATE FUNCTION order_count(cid INT)\nRETURNS INT\nREADS SQL DATA\nBEGIN\n  RETURN (SELECT COUNT(*) FROM orders WHERE customer_id = cid);\nEND"
                : "CREATE PROCEDURE top_customers()\nBEGIN\n  SELECT customer_id, SUM(total) AS spent\n  FROM orders\n  WHERE status <> 'cancelled'\n  GROUP BY customer_id\n  ORDER BY spent DESC\n  LIMIT 5;\nEND";
            return [['definition' => $sql]];
        }
        mt_srand(crc32('quarry:' . $table));
        $n = $table === 'orders' ? self::ROWS : min(self::ROWS, 20 + mt_rand(0, 40));
        $rows = [];
        $statuses = ['pending', 'delivered', 'shipped', 'cancelled'];
        for ($i = 1; $i <= $n; $i++) {
            $row = ['id' => (string) $i];
            switch ($table) {
                case 'categories':
                    $row['name'] = [
                        'Grocery',
                        'Home & Kitchen',
                        'Sports',
                        'Books',
                        'Toys',
                        'Electronics',
                        'Garden',
                        'Beauty',
                    ][($i - 1) % 8];
                    break;
                case 'customers':
                    $first = ['Liam', 'Chloe', 'Diego', 'Priya', 'Emma', 'Noah', 'Sofia', 'Mateo'][mt_rand(0, 7)];
                    $last = ['Garcia', 'Kim', 'Smith', 'Nguyen', 'Brown', 'Müller', 'Rossi', 'Silva'][mt_rand(0, 7)];
                    $row['name'] = "$first $last";
                    $row['email'] = strtolower("$first.$i@example.org");
                    $row['city'] = ['Berlin', 'Lisbon', 'Osaka', 'Austin', 'Turin', 'Perth'][mt_rand(0, 5)];
                    $row['country'] = ['DE', 'PT', 'JP', 'US', 'IT', 'AU'][mt_rand(0, 5)];
                    break;
                case 'employees':
                    $row['first_name'] = ['Ana', 'Ben', 'Carla', 'Dev', 'Elin'][mt_rand(0, 4)];
                    $row['last_name'] = ['Novak', 'Ortiz', 'Haddad', 'Lane', 'Fischer'][mt_rand(0, 4)];
                    $row['title'] = ['Support', 'Sales', 'Warehouse', 'Billing'][mt_rand(0, 3)];
                    break;
                case 'order_items':
                    $row['order_id'] = (string) mt_rand(1, self::ROWS);
                    $row['product_id'] = (string) mt_rand(1, 60);
                    $row['quantity'] = (string) mt_rand(1, 6);
                    $row['unit_price'] = number_format(mt_rand(300, 9000) / 100, 2);
                    break;
                case 'orders':
                    $row['customer_id'] = ($i % 20) === 0 ? 'NULL' : (string) mt_rand(150, 660);
                    $row['employee_id'] = (string) [7, 18][mt_rand(0, 1)];
                    $row['status'] = $statuses[mt_rand(0, 3)];
                    $day = mt_rand(0, 615); // 2024-11-11 + up to two years
                    $ts = gmmktime(0, 0, 0, 11, 11, 2024) + ($day * 86400) + mt_rand(0, 86399);
                    $row['ordered_at'] = gmdate('Y-m-d H:i:s', $ts);
                    $row['shipped_at'] =
                        $ts < gmmktime(0, 0, 0, 7, 1, 2025) && mt_rand(0, 9) < 6
                            ? gmdate('Y-m-d H:i:s', $ts + mt_rand(7200, 864000))
                            : 'NULL';
                    break;
                case 'products':
                    $row['name'] =
                        ['Espresso Machine', 'Desk Lamp', 'Trail Shoes', 'Cookware Set', 'Yoga Mat', 'Headphones'][(
                            $i - 1
                        ) % 6]
                        . ' '
                        . intdiv($i, 6 + 1);
                    $row['price'] = number_format(mt_rand(900, 25000) / 100, 2);
                    $row['stock'] = (string) mt_rand(0, 400);
                    break;
                case 'reviews':
                    $row['product_id'] = (string) mt_rand(1, 60);
                    $row['rating'] = (string) mt_rand(1, 5);
                    $row['comment'] = [
                        'Great value.',
                        'Arrived fast.',
                        'Works as described.',
                        'Would buy again.',
                    ][mt_rand(0, 3)];
                    $row['created_at'] = gmdate('Y-m-d H:i:s', gmmktime(0, 0, 0, 1, 1, 2025) + mt_rand(0, 40000000));
                    break;
                case 'customer_order_summary':
                    $row['customer_id'] = (string) mt_rand(150, 660);
                    $row['orders'] = (string) mt_rand(1, 9);
                    $row['lifetime'] = number_format(mt_rand(10000, 90000) / 100, 2);
                    break;
                case 'product_ratings':
                    $row['product_id'] = (string) mt_rand(1, 60);
                    $row['avg_rating'] = number_format(mt_rand(300, 500) / 100, 2);
                    $row['ratings_count'] = (string) mt_rand(3, 900);
                    break;
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /** The AI field's send: the question joins the conversation. */
    public function ask(): void
    {
        $q = trim($this->draft);
        if ($q === '') {
            return;
        }
        $this->asked[] = $q;
        $this->draft = '';
    }
}
