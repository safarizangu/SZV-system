<?php
use App\Models\CustomSafariRequest;
use App\Models\Database;

test('CustomSafariRequest stores a destinations array as JSON, not "Array"', function () {
    $id = (new CustomSafariRequest())->create([
        'full_name' => 'Test Traveller', 'email' => 'dest-test@example.test',
        'adults' => 2, 'destinations' => ['Serengeti', 'Zanzibar'],
    ]);
    $row = Database::getInstance()->query("SELECT destinations FROM custom_safari_requests WHERE id=" . (int)$id)->fetchColumn();
    Database::getInstance()->exec("DELETE FROM custom_safari_requests WHERE id=" . (int)$id);
    assertSame(['Serengeti', 'Zanzibar'], json_decode($row, true));
});
