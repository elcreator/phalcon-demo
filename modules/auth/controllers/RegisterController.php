<?php
/**
 * @author Artur Kyryliuk <mail@artur.work>
 */

namespace Auth\Controllers;

use Auth\Models\EmailUser;

class RegisterController extends BaseAuthController
{
    public function indexAction()
    {
        $email = $this->request->getPost('email', 'email', null, true);
        $fullname = $this->request->getPost('fullname', 'string', 'Anonymous', true);
        $password = $this->request->getPost('password', 'string', null, true);

        if (empty($email))
        {
            $this->_refuse(__('Cannot register. Please try again.'));
            return;
        }
        $passwordError = EmailUser::passwordError($this->request->getPost('password'));
        if ($passwordError)
        {
            $this->_refuse($passwordError);
            return;
        }
        if (EmailUser::findFirst(['email = ?0', 'bind' => [$email]]))
        {
            $this->_refuseDuplicate($email);
            return;
        }

        $user = new EmailUser();
        $user->email = $email;
        $user->fullname = $fullname;
        $user->password = $this->_getPasswordHash($password);
        $this->_setToken($user);
        $this->_setDefaultRightsOnRegister($user);
        try
        {
            $result = $user->create();
        }
        catch (\PDOException $e)
        {
            // Somebody else registered the address after the check above.
            if (!EmailUser::isEmailTakenError($e)) throw $e;
            $this->_refuseDuplicate($email);
            return;
        }
        if (!$result)
        {
            $this->log->notice('Error during registration ' . $email);
            $this->_refuse(__('Cannot register. Please try again.'));
            return;
        }

        $this->_processAuthenticated($user);
    }

    private function _refuseDuplicate(string $email)
    {
        $this->log->notice('Duplicate email registration ' . $email);
        $this->_refuse(__('User with provided email already exists!'));
    }

    private function _refuse(string $message)
    {
        $this->view->pick($this->_localizePath('content/auth'));
        $this->flash->error($message);
    }
}
