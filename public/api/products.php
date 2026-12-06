<?php
declare(strict_types=1);

/**
 * ITCS333 A5 — products CRUD API per README contract.
 * Uses  db() from  src/db.php and PREPARED STATEMENTS for all queries.
 */

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../src/db.php';

function respond(int $status, array $data): never
{
    http_response_code($status);
    echo json_encode($data);
    exit;
}

function parse_positive_int(mixed $value): ?int
{
    if (!is_string($value) && !is_int($value)) {
        return null;
    }
    $trimmed = trim((string) $value);
    if ($trimmed === '' || !ctype_digit($trimmed)) {
        return null;
    }
    $id = (int) $trimmed;
    return $id > 0 ? $id : null;
}

function read_json_object(): ?array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded) || array_is_list($decoded)) {
        return null;
    }
    return $decoded;
}

function validate_fields(array $input, bool $requireAll): array
{
    $clean = [];
    $errors = [];

    // name: required on POST, 1-100 chars
    if ($requireAll || array_key_exists('name', $input)) {
        if (!isset($input['name']) || !is_string($input['name'])) {
            $errors['name'] = 'Required string (1-100 characters)';
        } else {
            $name = trim($input['name']);
            $len = mb_strlen($name);
            if ($len < 1 || $len > 100) {
                $errors['name'] = 'Must be between 1 and 100 characters';
            } else {
                $clean['name'] = $name;
            }
        }
    }

    // price: required on POST, number >= 0
    if ($requireAll || array_key_exists('price', $input)) {
        $rawPrice = $input['price'] ?? null;
        $isNum = !is_bool($rawPrice) && (
            is_int($rawPrice) ||
            is_float($rawPrice) ||
            (is_string($rawPrice) && is_numeric(trim($rawPrice)))
        );
        if (!$isNum) {
            $errors['price'] = 'Required number greater than or equal to 0';
        } else {
            $price = (float) $rawPrice;
            if (!is_finite($price) || $price < 0) {
                $errors['price'] = 'Must be greater than or equal to 0';
            } else {
                $clean['price'] = $price;
            }
        }
    }

    // stock: optional int >= 0 (default 0 on POST)
    if (array_key_exists('stock', $input)) {
        $rawStock = $input['stock'];
        if (is_bool($rawStock)) {
            $errors['stock'] = 'Must be an integer greater than or equal to 0';
        } elseif (is_int($rawStock)) {
            if ($rawStock < 0) {
                $errors['stock'] = 'Must be greater than or equal to 0';
            } else {
                $clean['stock'] = $rawStock;
            }
        } elseif (is_string($rawStock) && preg_match('/^-?\d+$/', trim($rawStock))) {
            $stock = (int) trim($rawStock);
            if ($stock < 0) {
                $errors['stock'] = 'Must be greater than or equal to 0';
            } else {
                $clean['stock'] = $stock;
            }
        } else {
            $errors['stock'] = 'Must be an integer greater than or equal to 0';
        }
    } elseif ($requireAll) {
        $clean['stock'] = 0;
    }

    return [$clean, $errors];
}

function format_product(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'price' => (float) $row['price'],
        'stock' => (int) $row['stock'],
    ];
}

function find_product(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products WHERE id = :id');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : format_product($row);
}

try {
    $pdo = db();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

    if ($method === 'GET') {
        if (array_key_exists('id', $_GET)) {
            $id = parse_positive_int($_GET['id']);
            if ($id === null) {
                respond(404, ['error' => 'not found']);
            }

            $product = find_product($pdo, $id);
            if ($product === null) {
                respond(404, ['error' => 'not found']);
            }

            respond(200, $product);
        }

        $stmt = $pdo->prepare('SELECT id, name, price, stock FROM products ORDER BY id ASC');
        $stmt->execute();
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $products = array_map('format_product', $rows);
        respond(200, $products);
    }

    if ($method === 'POST') {
        $input = read_json_object();
        if ($input === null) {
            respond(422, [
                'error' => 'validation',
                'fields' => ['body' => 'Valid JSON object is required'],
            ]);
        }

        [$clean, $errors] = validate_fields($input, true);
        if (!empty($errors)) {
            respond(422, [
                'error' => 'validation',
                'fields' => $errors,
            ]);
        }

        $stmt = $pdo->prepare(
            'INSERT INTO products (name, price, stock) VALUES (:name, :price, :stock)'
        );
        $stmt->execute([
            ':name' => $clean['name'],
            ':price' => $clean['price'],
            ':stock' => $clean['stock'],
        ]);

        $newId = (int) $pdo->lastInsertId();
        $created = find_product($pdo, $newId);
        respond(201, $created ?? [
            'id' => $newId,
            'name' => $clean['name'],
            'price' => $clean['price'],
            'stock' => $clean['stock'],
        ]);
    }

    if ($method === 'PUT') {
        $id = parse_positive_int($_GET['id'] ?? null);
        if ($id === null) {
            respond(404, ['error' => 'not found']);
        }

        $existing = find_product($pdo, $id);
        if ($existing === null) {
            respond(404, ['error' => 'not found']);
        }

        $input = read_json_object();
        if ($input === null) {
            respond(422, [
                'error' => 'validation',
                'fields' => ['body' => 'Valid JSON object is required'],
            ]);
        }

        [$clean, $errors] = validate_fields($input, false);
        if (!empty($errors)) {
            respond(422, [
                'error' => 'validation',
                'fields' => $errors,
            ]);
        }

        if (empty($clean)) {
            respond(200, $existing);
        }

        $setParts = [];
        $params = [':id' => $id];

        foreach ($clean as $col => $val) {
            $setParts[] = "$col = :$col";
            $params[":$col"] = $val;
        }

        $sql = 'UPDATE products SET ' . implode(', ', $setParts) . ' WHERE id = :id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        $updated = find_product($pdo, $id);
        respond(200, $updated ?? $existing);
    }

    if ($method === 'DELETE') {
        $id = parse_positive_int($_GET['id'] ?? null);
        if ($id === null) {
            respond(404, ['error' => 'not found']);
        }

        $stmt = $pdo->prepare('DELETE FROM products WHERE id = :id');
        $stmt->execute([':id' => $id]);

        if ($stmt->rowCount() === 0) {
            respond(404, ['error' => 'not found']);
        }

        respond(200, ['deleted' => true]);
    }

    respond(405, ['error' => 'method not allowed']);
} catch (Throwable $e) {
    respond(500, ['error' => 'server error']);
}