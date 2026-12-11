<?php

declare(strict_types=1);

/* For licensing terms, see /license.txt */

namespace Chamilo\Tests\CoreBundle\Legacy;

use PHPUnit\Framework\TestCase;

/**
 * Every jqGrid action of model.ajax.php answers "total" and "page" from the pagination block that
 * sits between the count switch and the row switch. Removing the last case of the count switch once
 * took that block with it: every grid (careers, promotions, extra fields...) answered "total": null
 * and rendered "No records to view" although the count was right.
 */
class ModelAjaxPaginationTripwireTest extends TestCase
{
    private string $source;

    protected function setUp(): void
    {
        $this->source = (string) file_get_contents(__DIR__.'/../../../public/main/inc/ajax/model.ajax.php');
    }

    public function testTotalPagesIsComputedBeforeTheRowsAreRead(): void
    {
        $count = strpos($this->source, '$total_pages = 0;');
        $rows = strpos($this->source, "\$columns = [];\n\nswitch (\$action) {");

        $this->assertNotFalse($count, 'The pagination block ($total_pages) is missing from model.ajax.php');
        $this->assertNotFalse($rows, 'The row switch of model.ajax.php lost its $columns reset');
        $this->assertLessThan($rows, $count);
    }

    public function testTheCountSwitchRejectsUnknownActionsAndComputesStart(): void
    {
        $this->assertMatchesRegularExpression(
            '/default:\s+exit;\s+\}\s+\/\/ 3\. Calculating first, end, etc\s+\$total_pages = 0;.*?\$start = \$limit \* \$page - \$limit;/s',
            $this->source
        );
    }
}
