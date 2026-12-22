<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\Support\MailCompletionApiTestCase;

/**
 * Mail values that the server writes into Sieve or maildrop scripts and Postfix maps follow the formats and save
 * filters of ISPConfig 3.4, so no value adds lines or reaches another folder.
 */
class MailFormatParityTest extends MailCompletionApiTestCase
{
    public function test_the_autoresponder_loses_line_breaks_in_the_subject_and_html_tags(): void
    {
        $this->seedDomain();
        $id = $this->seedMailUser();

        $this->putJson("/api/v1/mail/users/{$id}/autoresponder", [
            'autoresponder' => true,
            'autoresponder_subject' => "Away\";\r\nredirect \"thief@other.test\";\n#<b>bold</b>",
            'autoresponder_text' => "Back <script>alert(1)</script>on <b>Monday</b>.\nBye",
        ], $this->authHeaders())->assertOk();

        $row = DB::table('mail_user')->where('mailuser_id', $id)->first();
        $this->assertSame('Away";redirect "thief@other.test";#bold', $row->autoresponder_subject);
        $this->assertSame("Back on Monday.\nBye", $row->autoresponder_text);
    }

    public function test_a_filter_moves_mail_only_into_a_folder_of_the_mailbox(): void
    {
        $this->seedDomain();
        $id = $this->seedMailUser();
        $payload = ['rulename' => 'r', 'source' => 'Subject', 'op' => 'contains', 'searchterm' => 'x', 'action' => 'move'];

        foreach (['..', '../other', 'Junk/../..', 'Junk/./x', '/Junk', 'Junk/', 'a//b'] as $target) {
            $this->postJson("/api/v1/mail/users/{$id}/filters", $payload + ['target' => $target], $this->authHeaders())
                ->assertStatus(422)->assertJsonValidationErrors('target');
        }
        foreach (['Junk', 'Archive/2026', '.hidden', 'a..b'] as $target) {
            $this->postJson("/api/v1/mail/users/{$id}/filters", $payload + ['target' => $target], $this->authHeaders())
                ->assertCreated();
        }
    }

    public function test_postfix_checks_and_relay_recipients_take_one_line(): void
    {
        $filter = ['server_id' => 1, 'type' => 'header', 'pattern' => '/^Subject: spam/', 'action' => 'PREPEND', 'data' => 'X-Flagged: yes'];
        $this->postJson('/api/v1/mail/content-filters', ['pattern' => "/a/ OK\n/b/"] + $filter, $this->authHeaders())
            ->assertStatus(422)->assertJsonValidationErrors('pattern');
        $this->postJson('/api/v1/mail/content-filters', ['data' => "X: y\r\n/z/ DISCARD"] + $filter, $this->authHeaders())
            ->assertStatus(422)->assertJsonValidationErrors('data');
        $id = (int) $this->postJson('/api/v1/mail/content-filters', $filter, $this->authHeaders())->assertCreated()->json('id');

        // A value stored before is kept when sent back unchanged.
        DB::table('mail_content_filter')->where('content_filter_id', $id)->update(['data' => "old\tvalue"]);
        $this->putJson("/api/v1/mail/content-filters/{$id}", ['data' => "old\tvalue", 'action' => 'WARN'], $this->authHeaders())->assertOk();

        foreach (['user@relay.test', '@relay.test'] as $source) {
            $this->postJson('/api/v1/mail/relay-recipients', ['server_id' => 1, 'source' => $source], $this->authHeaders())->assertCreated();
        }
        foreach (['plainname', 'a b@relay.test', 'a"b@relay.test'] as $source) {
            $this->postJson('/api/v1/mail/relay-recipients', ['server_id' => 1, 'source' => $source], $this->authHeaders())
                ->assertStatus(422)->assertJsonValidationErrors('source');
        }
        $this->postJson('/api/v1/mail/relay-recipients', ['server_id' => 1, 'source' => '@other.test', 'access' => 'REJECT'], $this->authHeaders())
            ->assertStatus(422)->assertJsonValidationErrors('access');
    }

    public function test_custom_rules_take_no_control_characters(): void
    {
        $this->seedDomain();
        $id = $this->seedMailUser();

        foreach (["keep;\0stop;", "keep;\x1bstop;"] as $script) {
            $this->putJson("/api/v1/mail/users/{$id}/spamfilter", ['custom_mailfilter' => $script], $this->authHeaders())
                ->assertStatus(422)->assertJsonValidationErrors('custom_mailfilter');
        }
        $this->putJson("/api/v1/mail/users/{$id}/spamfilter", ['custom_mailfilter' => "if true {\r\n\tkeep;\n}"], $this->authHeaders())
            ->assertOk();
    }
}
