<?php
include_once '../config/cors.php';
include_once '../config/database.php';
include_once '../config/Logger.php';

header("Content-Type: application/json; charset=UTF-8");

$database = new Database();
$db = $database->getConnection();
$data = json_decode(file_get_contents("php://input"));

/* 
Expected JSON:
{
    "branch_id": 1,
    "user_id": 5,
    "customer_name": "Walk-in",
    "total_amount": 1500.00,
    "payment_method": "cash", // or "gcash"
    "items": [
        { "product_id": 101, "quantity": 2, "price": 500.00 },
        { "product_id": 102, "quantity": 1, "price": 500.00 }
    ]
}
*/

if(
    !empty($data->branch_id) &&
    !empty($data->user_id) &&
    !empty($data->items) &&
    !empty($data->total_amount)
) {
    try {
        $db->beginTransaction();

        // 1. Get User's Active Shift
        $shiftId = null;
        $shiftQuery = "SELECT id FROM shifts WHERE user_id = :uid AND status = 'open' LIMIT 1";
        $shiftStmt = $db->prepare($shiftQuery);
        $shiftStmt->bindParam(':uid', $data->user_id);
        $shiftStmt->execute();
        if ($shiftStmt->rowCount() > 0) {
            $shiftRow = $shiftStmt->fetch(PDO::FETCH_ASSOC);
            $shiftId = $shiftRow['id'];
        }

        // 2. Create Sale Record
        $transactionId = date('YmdHis') . rand(100, 999);
        $saleQuery = "INSERT INTO sales (transaction_id, branch_id, cashier_id, shift_id, customer_name, total, payment_method, status, created_at) 
                      VALUES (:txn, :bid, :uid, :sid, :cust, :total, :method, 'completed', NOW())";
        
        $stmt = $db->prepare($saleQuery);
        $custName = !empty($data->customer_name) ? $data->customer_name : 'Walk-in';
        $payMethod = !empty($data->payment_method) ? $data->payment_method : 'cash';

        $stmt->bindParam(':txn', $transactionId);
        $stmt->bindParam(':bid', $data->branch_id);
        $stmt->bindParam(':uid', $data->user_id); // Maps to cashier_id
        $stmt->bindParam(':sid', $shiftId); // New Shift ID
        $stmt->bindParam(':cust', $custName);
        $stmt->bindParam(':total', $data->total_amount);
        $stmt->bindParam(':method', $payMethod);
        $stmt->execute();
        
        $saleId = $db->lastInsertId();

        // 3. Process Items (Insert Sale Item & Deduct Stock)
        $itemQuery = "INSERT INTO sale_items (sale_id, product_id, quantity, price_at_sale, cost_price, subtotal) VALUES (:sid, :pid, :qty, :price, :cost, :sub)";
        $stockQuery = "UPDATE inventory SET quantity = quantity - :qty WHERE product_id = :pid AND branch_id = :bid AND quantity >= :qty";
        
        // Helper to get product cost
        $costQuery = "SELECT cost_price FROM products WHERE id = :pid";
        $costStmt = $db->prepare($costQuery);

        $itemStmt = $db->prepare($itemQuery);
        $stockStmt = $db->prepare($stockQuery);

        foreach($data->items as $item) {
            // Get Cost Price
            $costStmt->bindParam(':pid', $item->product_id);
            $costStmt->execute();
            $costRow = $costStmt->fetch(PDO::FETCH_ASSOC);
            $costPrice = $costRow ? $costRow['cost_price'] : 0.00;
            $subtotal = $item->price * $item->quantity;

            // Insert Sale Item
            $itemStmt->bindParam(':sid', $saleId);
            $itemStmt->bindParam(':pid', $item->product_id);
            $itemStmt->bindParam(':qty', $item->quantity);
            $itemStmt->bindParam(':price', $item->price);
            $itemStmt->bindParam(':cost', $costPrice); // Track Cost
            $itemStmt->bindParam(':sub', $subtotal); // Standardize subtotal
            $itemStmt->execute();

            // Deduct Stock
            $stockStmt->bindParam(':qty', $item->quantity);
            $stockStmt->bindParam(':pid', $item->product_id);
            $stockStmt->bindParam(':bid', $data->branch_id);
            $stockStmt->execute();

            if($stockStmt->rowCount() == 0) {
                // If rowCount is 0, it means either product/branch invalid OR quantity < requested (Constraint Check)
                throw new Exception("Insufficient stock for Product ID: " . $item->product_id);
            }
        }

        $db->commit();
        
        // Log Sale
        Logger::log($db, $data->user_id, 'Sale Created', "Transaction ID: " . $transactionId . " | Total: " . $data->total_amount);

        http_response_code(201);
        echo json_encode(array("message" => "Sale processed successfully.", "sale_id" => $saleId, "transaction_id" => $transactionId));

    } catch (Exception $e) {
        $db->rollBack();
        http_response_code(503);
        echo json_encode(array("message" => "Transaction Failed: " . $e->getMessage()));
    }
} else {
    http_response_code(400);
    echo json_encode(array("message" => "Incomplete data."));
}
?>
