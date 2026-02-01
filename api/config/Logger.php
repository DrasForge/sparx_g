<?php
class Logger {
    // Log an action to the audit_logs table
    public static function log($db, $userId, $action, $details = null) {
        try {
            // Get IP Address
            $ip = $_SERVER['REMOTE_ADDR'];
            if (!empty($_SERVER['HTTP_CLIENT_IP'])) {
                $ip = $_SERVER['HTTP_CLIENT_IP'];
            } elseif (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
                $ip = $_SERVER['HTTP_X_FORWARDED_FOR'];
            }

            $query = "INSERT INTO audit_logs (user_id, action, details, ip_address, created_at) VALUES (:uid, :action, :details, :ip, NOW())";
            $stmt = $db->prepare($query);

            // Handle cases where userId might be null (e.g., failed login with invalid user)
            // But audit_logs usually requires a valid user_id foreign key. 
            // If user is not logged in/known, we might skip or record as NULL if table allows.
            // Our schema says: user_id INT, FOREIGN KEY. So it must be valid or NULL.
            // If userId is unknown, we pass NULL.

            $stmt->bindParam(':uid', $userId);
            $stmt->bindParam(':action', $action);
            $stmt->bindParam(':details', $details);
            $stmt->bindParam(':ip', $ip);

            $stmt->execute();
        } catch (Exception $e) {
            // Silently fail logging to not disrupt main flow, or log to file
            error_log("Audit Log Error: " . $e->getMessage());
        }
    }
}
?>
