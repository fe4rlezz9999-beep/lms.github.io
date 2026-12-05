# lms.github.io
# Loan Management System (LMS)

A web-based Loan Management System built with **PHP (PDO)**, **MySQL**, **HTML5**, **Bootstrap**, and **JavaScript**, localized in **KHR**.

## Key Features
- **General Manager (GM) Dashboard:** Date filtering to monitor collections, cashier verifications, and overdue loan cases/amounts, plus CO performance overview.
- **Credit Officer (CO) Dashboard & Customers:** Manage assigned customers and loans across Day, Week, Half Month, and Month terms, view accurate durations, collect payments, and mark completed loans as **Paid Off**.
- **Cashier (CS) Dashboard:** Track daily collections, pending vs. verified settlements, and due/overdue customers.

## Deployment Note
GitHub repositories host source code and static assets. To run this PHP + MySQL application live on the web, deploy `lms_project` to a PHP/MySQL hosting environment or VPS, import the MySQL database, update `config/db.php`, enable HTTPS, and disable error display in production.
