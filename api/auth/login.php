<?php
include_once '../config/cors.php';
include_once '../config/database.php';
include_once '../config/Logger.php';
// require '../../vendor/autoload.php'; // Dependency removed to avoid 500 error if composer not run
// Actually, without composer, I'll use a simple random token + database session or a manual JWT implementation helper for now to avoid dependency hell if composer isn't requested.
// BUT, better to just return the user Role and generic token for now.

// Simple Login Implementation
header("Content-Type: application/json; charset=UTF-8");

$database = new Database();
$db = $database->getConnection();

$data = json_decode(file_get_contents("php://input"));

if(isset($data->username) && isset($data->password)) {
    $query = "SELECT id, username, password_hash, role, branch_id FROM users WHERE username = :username LIMIT 0,1";
    $stmt = $db->prepare($query);
    $stmt->bindParam(':username', $data->username);
    $stmt->execute();
    
    if($stmt->rowCount() > 0) {
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        // Verify password
        if(password_verify($data->password, $row['password_hash'])) {
            // Generate a simple token (normally would use JWT library)
            $token = bin2hex(random_bytes(32));
            
            // Log Success
            Logger::log($db, $row['id'], 'Login Success', 'User logged in via Web');

            http_response_code(200);
            echo json_encode(array(
                "message" => "Login successful.",
                "token" => $token, // Placeholder for real JWT
                "user" => array(
                    "id" => $row['id'],
                    "username" => $row['username'],
                    "role" => $row['role'],
                    "branch_id" => $row['branch_id']
                )
            ));
        } else {
            // Log Failure (Password)
            Logger::log($db, $row['id'], 'Login Failed', 'Invalid Password Attempt');
            
            http_response_code(401);
            echo json_encode(array("message" => "Invalid password."));
        }
    } else {
        // Log Failure (User Not Found) - We don't have an ID, so pass NULL or 0 if schema permits.
        // Assuming NULL is allowed for user_id in audit_logs? Schema said "INT, FOREIGN KEY (user_id) REFERENCES users(id)".
        // If it enforces FK, we can't insert NULL unless column is nullable.
        // Schema: `user_id INT` (nullable by default unless NOT NULL specified).
        // Let's check schema: `user_id INT` (it didn't say NOT NULL in my previous read, but let's be safe. 
        // Wait, schema read in step 667 said: `user_id INT, ... FOREIGN KEY`.
        // If strict mode, it might fail if user doesn't exist.
        // Better to skip logging for non-existent users to avoid DB errors or log with a System User ID if one existed.
        // I will skip logging for "User not found" to be safe and avoid FK constraint errors.
        
        http_response_code(401);
        echo json_encode(array("message" => "User not found."));
    }
} else {
    http_response_code(400);
    echo json_encode(array("message" => "Incomplete data."));
}
?>
