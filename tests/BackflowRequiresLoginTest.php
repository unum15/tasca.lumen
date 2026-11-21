<?php

// The backflow PDFs/HTML used to be opened with a plain window.open(), which can't
// send the login token, so these controllers had login turned off. The frontend now
// fetches them with the token; make sure they stay behind login.
class BackflowRequiresLoginTest extends TestCase
{
    public function routes()
    {
        return [
            ['/backflow_test_reports'],
            ['/backflow_test_report/1'],
            ['/backflow_test_report/1/pdf'],
            ['/backflow_test_reports/pdf?backflow_test_report_id[]=1'],
            ['/backflow_test_reports/html?backflow_test_report_id[]=1'],
            ['/backflow_assemblies'],
            ['/backflow_assembly/1'],
            ['/backflow_assemblies/tags/pdf?backflow_assembly_id[]=1'],
        ];
    }

    /**
     * @dataProvider routes
     */
    public function testRequiresLogin($url)
    {
        $this->get($url)->seeStatusCode(401);
    }

    public function documentsWithoutIds()
    {
        return [
            ['/backflow_test_reports/pdf'],
            ['/backflow_test_reports/html'],
            ['/backflow_assemblies/tags/pdf'],
        ];
    }

    /**
     * Nothing selected (e.g. no recent test reports) is a validation error, not a 500.
     * @dataProvider documentsWithoutIds
     */
    public function testDocumentsWithoutIdsAre422($url)
    {
        $this->actingAs($this->getAdminUser())->get($url)->seeStatusCode(422);
    }
}
