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
            ->and(array_keys($forms))->toBe(['register', 'signIn', 'forgot', 'reset', 'confirm'])
            ->and(array_column($forms, 'operation'))->toBe(['createAvatar', 'signIn', 'requestPasswordReset', 'resetPassword', 'confirmEmail'])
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
            ->and($register['sends'])->toBe(['confirmEmail' => true, 'link' => ['form' => 'confirm']])
            ->and($register['done'])->toBe(['made' => 'registered', 'confirm' => 'registered_confirm', 'notSent' => 'registered_not_sent', 'test' => 'registered_test']);
    });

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
            ->and($forms['confirm'])->toMatchArray(['title' => 'confirm_title', 'description' => ['confirm_text'], 'done' => ['done' => 'confirmed']])
            ->and($forms['confirm']['resend'])->toMatchArray(['operation' => 'requestEmailConfirmation', 'title' => 'resend_title', 'submit' => 'resend_button', 'sends' => ['link' => ['form' => 'confirm']]]);
    });

    test('says every text by a key of the catalog, the ones the sites have today', function () {
        $keys = [];
        // The codes of the problems kept quiet, and whom a form is for, are no texts
        $forms = array_map(static fn(array $form): array => array_diff_key($form, ['quiet' => 1, 'for' => 1]), Account::document());
        array_walk_recursive($forms, static function ($value, $key) use (&$keys): void {
            is_string($value) && !in_array($key, ['name', 'type', 'operation', 'method', 'path', 'pattern', 'autocomplete', 'confirms', 'site', 'from', 'form', 'widget', 'value', 'label', 'picture', 'empty'], true) && ($keys[] = $value);
            in_array($key, ['label', 'empty'], true) && is_string($value) && !in_array($value, ['label'], true) && ($keys[] = $value);
        });

        expect(array_values(array_diff(array_unique($keys), array_keys(Catalog::MESSAGES))))->toBe([])
            // No new text: nothing to translate
            ->and(array_values(array_intersect(Catalog::PENDING, array_unique($keys))))->toBe(['registered_not_sent']);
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
