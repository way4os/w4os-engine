<?php

declare(strict_types=1);

namespace W4OS\Engine\Api;

use W4OS\Engine\Models\Avatar;

/**
 * The forms a visitor fills for their own account, said once for every site (`x-account` of the contract): the registration, the
 * sign-in, the forgotten password, the new password, the confirmation of an email. Each is for an operation of the contract
 * (`operation`, `method`, `path`) and says its fields in their order, with their rules and their help, as any form of the
 * contract; its `title`, `description`, `submit`; what the site adds to what it sends (`sends`); and the texts it says after,
 * by outcome (`done`). A site draws them with its one form renderer, and decides none of this.
 *
 *     Account::document()['register']['fields'];   // firstName, lastName, email, password, passwordConfirm, model, terms
 *
 * What is the site's part is said on the field or the form:
 * - `confirms`: the field is typed to check another one (`mismatch`, the text when they differ); it is never sent;
 * - `site` (`terms`): the field is about a page of the site, shown when the site has it, its link in the label; never sent
 *   (`refused`, the text when it is not agreed);
 * - `from` (`query`): the value comes with the address of the page (the token of a link), never typed (`missing`, the text
 *   when the page is opened without it);
 * - `sends.link` (`form`): the address of the page of the site that shows that form, `{token}` in it;
 * - `sends.held`: a site that keeps its accounts and its avatars linked says which of its accounts holds the name asked: the
 *   email of that account (`held` of createAvatar), the name taken by that email alone (`name-held`);
 * - `links`: the other forms its page leads to, each by its name (`form`: the site puts the address of the page that shows
 *   it), the key of its text (`label`) and of what is said before it (`intro`); `guest` for one shown only when nobody is
 *   signed in, `open` for one shown only while the grid takes new avatars. A page shows one form, never two;
 * - `for` (`no-avatar`): the form is never shown to someone who has an avatar; (`avatar`): only to someone signed in who has one;
 * - `from` (`account`): the value is the one of who is signed in (their email), filled by the site, never typed;
 * - `settings` and `condition`: the form is shown while the settings of that group meet the condition, as a field is;
 * - `quiet`: the codes of the problems of the operation the visitor is never told (a forgotten password asked for a name
 *   nobody has): the site says what it says when the operation is done.
 */
final class Account
{
    /**
     * The forms, by name.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function document(): array
    {
        $creation = array_column(Avatar::creationForm()['fields'], null, 'name');
        $password = static fn(string $label): array => ['name' => 'password', 'type' => 'secret', 'label' => $label, 'required' => true, 'description' => 'password_help', 'autocomplete' => 'new-password'];
        $again = ['name' => 'passwordConfirm', 'type' => 'secret', 'label' => 'password_confirm', 'required' => true, 'autocomplete' => 'new-password', 'confirms' => 'password', 'mismatch' => 'error_password_match'];
        $token = static fn(?string $missing): array => ['name' => 'token', 'type' => 'hidden', 'from' => 'query', 'required' => true] + ($missing === null ? [] : ['missing' => $missing]);

        return [
            // A new avatar, by whoever it is for: the fields a manager's form has, its email required, its password twice
            'register' => self::operation('createAvatar') + [
                'title' => 'register_title',
                'description' => ['register_text'],
                'fields' => [
                    $creation['firstName'] + ['autocomplete' => 'given-name'],
                    $creation['lastName'] + ['autocomplete' => 'family-name'],
                    ['required' => true, 'autocomplete' => 'email'] + $creation['email'],
                    ['autocomplete' => 'new-password'] + $creation['password'],
                    $again,
                    $creation['model'],
                    ['name' => 'terms', 'type' => 'boolean', 'label' => 'terms_agree', 'required' => true, 'site' => 'terms', 'refused' => 'error_terms'],
                ],
                'submit' => 'register_button',
                // The email is confirmed before the avatar is made: the link of the mail leads to the confirmation
                'sends' => ['confirmEmail' => true, 'link' => ['form' => 'confirm'], 'held' => true],
                'done' => ['made' => 'registered', 'confirm' => 'registered_confirm', 'notSent' => 'registered_not_sent', 'test' => 'registered_test'],
                // Never shown to someone who has an avatar; who is not signed in is led to the sign-in
                'for' => 'no-avatar',
                'links' => [['form' => 'signIn', 'label' => 'log_in', 'intro' => 'have_avatar', 'guest' => true]],
            ],
            // Another avatar, by someone signed in who has one: its name and its password; its email the one of who makes it,
            // confirmed already, so it is made at once; while the grid takes new avatars and allows several for one email
            'another' => self::operation('createAvatar') + [
                'title' => 'another_title',
                'description' => ['another_text'],
                'fields' => [
                    $creation['firstName'] + ['autocomplete' => 'given-name'],
                    $creation['lastName'] + ['autocomplete' => 'family-name'],
                    ['name' => 'email', 'type' => 'hidden', 'from' => 'account', 'required' => true],
                    ['autocomplete' => 'new-password'] + $creation['password'],
                    $again,
                    $creation['model'],
                ],
                'submit' => 'another_button',
                // A name an account of the site holds: the one of who makes it passes, another's is refused
                'sends' => ['held' => true],
                'done' => ['made' => 'another_made'],
                'for' => 'avatar',
                'settings' => 'avatars',
                'condition' => ['registration' => ['open'], 'allowMultipleAvatars' => [true]],
            ],
            'signIn' => self::operation('signIn') + [
                'title' => 'login_title',
                'fields' => [
                    ['name' => 'name', 'type' => 'string', 'label' => 'login', 'required' => true, 'autocomplete' => 'username'],
                    ['name' => 'password', 'type' => 'secret', 'label' => 'password', 'required' => true, 'autocomplete' => 'current-password'],
                ],
                'submit' => 'log_in',
                'failed' => 'sign_in_failed',
                // The registration while the grid takes new avatars, and the forgotten password
                'links' => [['form' => 'register', 'label' => 'register', 'open' => true], ['form' => 'forgot', 'label' => 'forgot_title']],
            ],
            'forgot' => self::operation('requestPasswordReset') + [
                'title' => 'forgot_title',
                'description' => ['forgot_text'],
                'fields' => [['name' => 'name', 'type' => 'string', 'label' => 'login', 'required' => true, 'autocomplete' => 'username']],
                'submit' => 'forgot_button',
                'sends' => ['link' => ['form' => 'reset']],
                // The same whether an avatar has this name or this email, or none
                'done' => ['sent' => 'forgot_sent', 'test' => 'forgot_test'],
                'quiet' => ['not-found'],
                'links' => [['form' => 'signIn', 'label' => 'log_in']],
            ],
            'reset' => self::operation('resetPassword') + [
                'title' => 'reset_title',
                'description' => ['reset_text'],
                'fields' => [$token('reset_no_token'), $password('new_password'), $again],
                'submit' => 'reset_button',
                'done' => ['done' => 'reset_done'],
                // Where to ask for a link, for a page opened without one
                'links' => [['form' => 'forgot', 'label' => 'forgot_title']],
            ],
            // The link of a mail: its token alone, nothing typed; and the way to get another link
            'confirm' => self::operation('confirmEmail') + [
                'title' => 'confirm_title',
                'description' => ['confirm_text'],
                'fields' => [$token(null)],
                'submit' => 'confirm_button',
                // An avatar made, or the new email of one (meta emailChanged of the answer)
                'done' => ['done' => 'confirmed', 'changed' => 'email_changed'],
                'resend' => self::operation('requestEmailConfirmation') + [
                    'title' => 'resend_title',
                    'fields' => [['name' => 'avatar', 'type' => 'string', 'label' => 'avatar_name', 'required' => true, 'autocomplete' => 'username']],
                    'submit' => 'resend_button',
                    'sends' => ['link' => ['form' => 'confirm']],
                    'done' => ['sent' => 'confirm_resent', 'test' => 'confirm_resent_test'],
                ],
            ],
        ];
    }

    /** The operations of the forms, where each is asked. */
    private const OPERATIONS = [
        'createAvatar' => ['POST', '/grids/{grid}/avatars'],
        'signIn' => ['POST', '/grids/{grid}/sign-ins'],
        'requestPasswordReset' => ['POST', '/grids/{grid}/password-resets'],
        'resetPassword' => ['POST', '/grids/{grid}/password-resets/complete'],
        'confirmEmail' => ['POST', '/grids/{grid}/email-confirmations/complete'],
        'requestEmailConfirmation' => ['POST', '/grids/{grid}/email-confirmations'],
    ];

    /** @return array{operation:string,method:string,path:string} */
    private static function operation(string $id): array
    {
        return ['operation' => $id, 'method' => self::OPERATIONS[$id][0], 'path' => self::OPERATIONS[$id][1]];
    }
}
