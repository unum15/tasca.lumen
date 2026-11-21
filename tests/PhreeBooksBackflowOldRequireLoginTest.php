<?php

// PhreeBooksController and BackflowOldController had login commented out, which
// exposed the PhreeBooks contacts/address book and let anyone write to PhreeBooks and
// create Tasca clients. The app calls them with the login token, so keep them behind it.
class PhreeBooksBackflowOldRequireLoginTest extends TestCase
{
    public function routes()
    {
        return [
            ['get', '/phree_books/contacts'],
            ['get', '/phree_books/addresses'],
            ['get', '/phree_books/matches'],
            ['get', '/phree_books/clients'],
            ['post', '/phree_books/client/1'],
            ['patch', '/phree_books/client/1/match'],
            ['post', '/phree_books/contact/1'],
            ['post', '/phree_books/property/1'],
            ['put', '/phree_books/client/1'],
            ['put', '/phree_books/contact/1'],
            ['put', '/phree_books/property/1'],
            ['get', '/backflow_old'],
            ['post', '/backflow_old'],
            ['get', '/backflow_old/1'],
            ['patch', '/backflow_old/1'],
            ['delete', '/backflow_old/1'],
            ['get', '/backflow_old/zips'],
            ['get', '/backflow_old/groups'],
            ['post', '/backflow_old/export/1'],
            ['post', '/backflow_old/export/client/1'],
            ['post', '/backflow_old/export/property/1'],
        ];
    }

    /**
     * @dataProvider routes
     */
    public function testRequiresLogin($method, $url)
    {
        $this->$method($url)->seeStatusCode(401);
    }
}
