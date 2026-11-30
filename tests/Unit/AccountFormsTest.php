<?php

declare(strict_types=1);

/**
 * The forms a visitor fills for their own account are said once, by the engine (`x-account` of the contract): the registration,
 * the sign-in, the forgotten password, the new password, the confirmation of an email. Each its fields in their order, their
 * rules and their help, its button, what it sends and what the site says after. A site draws them with its one form renderer.
 */

use W4OS\Engine\Api\Account;
use W4OS\Engine\Api\Contract;
use W4OS\Engine\I18n\Catalog;
use W4OS\Engine\Models\Avatar;

describe('The forms of an account', function () {
    test('are in the contract, each for an operation it has: the registration, the sign-in, the forgotten password, the new one, the confirmation', function () {
        $document = Contract::document();
        $forms = $document['x-account'];
        $operations = [];
        foreach ($document['paths'] as $path => $methods) {
            foreach ($methods as $method => $operation) {
                is_array($operation) && isset($operation['operationId']) && ($operations[$operation['operationId']] = strtoupper($method) . ' ' . $path);
            }
        }

        expect($forms)->toBe(Account::document())
            ->and(array_keys($forms))->toBe(['register', 'another', 'signIn', 'forgot', 'reset', 'confirm'])
            ->and(array_column($forms, 'operation'))->toBe(['createAvatar', 'createAvatar', 'signIn', 'requestPasswordReset', 'resetPassword', 'confirmEmail'])
            // Each says the operation, and where it is asked
            ->and(array_map(static fn(array $form): string => $form['method'] . ' ' . $form['path'], $forms))->toBe(array_combine(array_keys($forms), array_map(static fn(array $form): string => $operations[$form['operation']] ?? '', $forms)))
            ->and($document['info']['description'])->toContain('x-account');
    });

    test('the registration: the fields of a new avatar, its email required, its password twice, the terms of the site', function () {
        $register = Account::document()['register'];
        $fields = array_column($register['fields'], null, 'name');
        $creation = array_column(Avatar::creationForm()['fields'], null, 'name');

        expect(array_keys($fields))->toBe(['firstName', 'lastName', 'email', 'password', 'passwordConfirm', 'model', 'terms'])
            ->and($register)->toMatchArray(['title' => 'register_title', 'description' => ['register_text'], 'submit' => 'register_button'])
            // The rules of a name are the ones a manager's form has: said once
            ->and(array_intersect_key($fields['firstName'], ['pattern' => 1, 'maxLength' => 1, 'required' => 1, 'description' => 1]))
            ->toBe(array_intersect_key($creation['firstName'], ['pattern' => 1, 'maxLength' => 1, 'required' => 1, 'description' => 1]))
            ->and($fields['firstName']['autocomplete'])->toBe('given-name')
            ->and($fields['email'])->toMatchArray(['type' => 'email', 'required' => true, 'autocomplete' => 'email'])
            ->and($fields['password'])->toMatchArray(['type' => 'secret', 'required' => true, 'description' => 'password_help', 'autocomplete' => 'new-password'])
            // Typed twice: the site checks they are the same and sends one
            ->and($fields['passwordConfirm'])->toMatchArray(['type' => 'secret', 'label' => 'password_confirm', 'required' => true, 'confirms' => 'password', 'mismatch' => 'error_password_match'])
            ->and($fields['model'])->toBe($creation['model'])
            // The terms: the site's own page, shown when it has one; its link in the label, never sent
            ->and($fields['terms'])->toBe(['name' => 'terms', 'type' => 'boolean', 'label' => 'terms_agree', 'required' => true, 'site' => 'terms', 'refused' => 'error_terms'])
            // What the site adds: the email to confirm, by the page of the site that takes the token
            // and which account of the site holds the name asked, where it keeps its accounts and avatars linked
            ->and($register['sends'])->toBe(['confirmEmail' => true, 'link' => ['form' => 'confirm'], 'held' => true])
            ->and($register['done'])->toBe(['made' => 'registered', 'confirm' => 'registered_confirm', 'notSent' => 'registered_not_sent', 'test' => 'registered_test']);
    });

    test('another avatar, for someone signed in who has one: its name and its password, the email of who makes it, while the grid allows several', function () {
        $another = Account::document()['another'];
        $register = Account::document()['register'];

        expect($another)->toMatchArray(['operation' => 'createAvatar', 'method' => 'POST', 'path' => '/grids/{grid}/avatars', 'title' => 'another_title', 'submit' => 'another_button', 'for' => 'avatar'])
            ->and(array_column($another['fields'], 'name'))->toBe(['firstName', 'lastName', 'email', 'password', 'passwordConfirm', 'model'])
            // The name and the password as for the registration; the email is the one of who makes it, the site fills it, never typed
            ->and(array_slice($another['fields'], 0, 2))->toBe(array_slice($register['fields'], 0, 2))
            ->and($another['fields'][2])->toBe(['name' => 'email', 'type' => 'hidden', 'from' => 'account', 'required' => true])
            ->and($another['fields'][4])->toBe($register['fields'][4])
            // Its email is confirmed already: the avatar is made at once, no mail
            ->and($another['sends'])->toBe(['held' => true])
            ->and($another['done'])->toBe(['made' => 'another_made'])
            // Shown while the grid takes new avatars and allows several for one email: the settings of the avatars say it
            ->and($another['settings'])->toBe('avatars')
            ->and($another['condition'])->toBe(['registration' => ['open'], 'allowMultipleAvatars' => [true]])
            ->and(Catalog::MESSAGES['another_title'])->toBe('Create Another Avatar')
            ->and(sprintf(Catalog::MESSAGES['another_made'], 'Ada Second'))->toBe('Avatar Ada Second created. Log in with its name and its password.');
    });

    test('another avatar is made at once, with the email of who makes it, and both are the avatars of that email', function () {
        W4OS\Engine\Data\Connections::using(static fn() => avatar_creation_database());
        avatars_in(avatar_creation_database());
        $router = new W4OS\Engine\Api\Router(machine_api(avatar_grid()));
        $email = 'ada@example.org';

        // As a site sends the form: the name typed, the password, the email of the avatar signed in
        $made = $router->post('/grids/demo/avatars', ['data' => ['type' => 'avatars', 'attributes' => ['firstName' => 'Ada', 'lastName' => 'Second', 'password' => 'secret-2', 'email' => $email]]]);
        $theirs = array_column(array_column($router->get('/grids/demo/avatars-by-email', ['email' => $email])->document['data'], 'attributes'), 'name');

        expect($made->status)->toBe(201)
            ->and($made->document['data']['attributes'])->toMatchArray(['name' => 'Ada Second', 'email' => $email])
            ->and($made->document['data']['attributes']['status'] ?? null)->toBe('active')
            ->and($theirs)->toContain('Ada Love', 'Ada Second');
    })->skip(fn() => !function_exists('avatar_creation_database'), 'needs the avatars of AvatarTest');

    test('the sign-in, the forgotten password and the new one: what each asks, in plain fields', function () {
        $forms = Account::document();
        $names = static fn(string $form): array => array_column($forms[$form]['fields'], 'name');
        $reset = array_column($forms['reset']['fields'], null, 'name');

        expect($names('signIn'))->toBe(['name', 'password'])
            ->and($forms['signIn'])->toMatchArray(['title' => 'login_title', 'submit' => 'log_in', 'failed' => 'sign_in_failed'])
            // A name or an email in one field
            ->and($forms['signIn']['fields'][0])->toBe(['name' => 'name', 'type' => 'string', 'label' => 'login', 'required' => true, 'autocomplete' => 'username'])
            ->and($names('forgot'))->toBe(['name'])
            ->and($forms['forgot'])->toMatchArray(['title' => 'forgot_title', 'description' => ['forgot_text'], 'submit' => 'forgot_button', 'sends' => ['link' => ['form' => 'reset']]])
            // The same answer whether somebody has this name or not
            ->and($forms['forgot']['done'])->toBe(['sent' => 'forgot_sent', 'test' => 'forgot_test'])
            // A visitor never learns from the answer whether a name is someone's
            ->and($forms['forgot']['quiet'])->toBe(['not-found'])
            ->and(array_filter(array_column($forms, 'quiet', 'operation')))->toBe(['requestPasswordReset' => ['not-found']])
            ->and($names('reset'))->toBe(['token', 'password', 'passwordConfirm'])
            // Its token comes with the address of the page, never typed
            ->and($reset['token'])->toBe(['name' => 'token', 'type' => 'hidden', 'from' => 'query', 'required' => true, 'missing' => 'reset_no_token'])
            ->and($reset['password'])->toMatchArray(['label' => 'new_password', 'description' => 'password_help'])
            ->and($reset['passwordConfirm']['confirms'])->toBe('password')
            ->and($forms['reset']['done'])->toBe(['done' => 'reset_done'])
            // The confirmation: the token of the address alone, and the way to ask for another link
            ->and($names('confirm'))->toBe(['token'])
            // Its button its own; done, an avatar made, or the new email of one (the answer says it: meta emailChanged)
            ->and($forms['confirm'])->toMatchArray(['title' => 'confirm_title', 'description' => ['confirm_text'], 'submit' => 'confirm_button', 'done' => ['done' => 'confirmed', 'changed' => 'email_changed']])
            ->and($forms['confirm']['resend'])->toMatchArray(['operation' => 'requestEmailConfirmation', 'title' => 'resend_title', 'submit' => 'resend_button', 'sends' => ['link' => ['form' => 'confirm']]]);
    });

    test('says every text by a key of the catalog, the ones the sites have today', function () {
        $keys = [];
        // The codes of the problems kept quiet, and whom a form is for, are no texts
        $forms = array_map(static fn(array $form): array => array_diff_key($form, ['quiet' => 1, 'for' => 1, 'settings' => 1, 'condition' => 1]), Account::document());
        array_walk_recursive($forms, static function ($value, $key) use (&$keys): void {
            is_string($value) && !in_array($key, ['name', 'type', 'operation', 'method', 'path', 'pattern', 'autocomplete', 'confirms', 'site', 'from', 'form', 'widget', 'value', 'label', 'picture', 'empty'], true) && ($keys[] = $value);
            in_array($key, ['label', 'empty'], true) && is_string($value) && !in_array($value, ['label'], true) && ($keys[] = $value);
        });

        expect(array_values(array_diff(array_unique($keys), array_keys(Catalog::MESSAGES))))->toBe([])
            // No new text: nothing to translate
            ->and(array_values(array_intersect(Catalog::PENDING, array_unique($keys))))->toBe(['confirm_button', 'registered_not_sent', 'another_title', 'another_text', 'another_button', 'another_made']);
    });

    test('each say the forms their page leads to: one form a page, the others a link away', function () {
        $forms = Account::document();
        $names = array_keys($forms);

        expect($forms['signIn']['links'])->toBe([['form' => 'register', 'label' => 'register', 'open' => true], ['form' => 'forgot', 'label' => 'forgot_title']])
            // The registration: never for someone who has an avatar; who is not signed in is led to the sign-in
            ->and($forms['register']['for'])->toBe('no-avatar')
            ->and($forms['register']['links'])->toBe([['form' => 'signIn', 'label' => 'log_in', 'intro' => 'have_avatar', 'guest' => true]])
            ->and($forms['forgot']['links'])->toBe([['form' => 'signIn', 'label' => 'log_in']])
            ->and($forms['reset']['links'])->toBe([['form' => 'forgot', 'label' => 'forgot_title']])
            ->and($forms['confirm'])->not->toHaveKey('links');
        foreach ($forms as $form) {
            foreach ($form['links'] ?? [] as $link) {
                // A link leads to a form there is, and says it with texts of the catalog
                expect($names)->toContain($link['form'])
                    ->and(Catalog::MESSAGES)->toHaveKeys(array_values(array_intersect_key($link, ['label' => 1, 'intro' => 1])));
            }
        }
    });
});
