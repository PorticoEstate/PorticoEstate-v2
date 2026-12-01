<?php

namespace App\modules\phpgwapi\middleware;

use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Slim\Psr7\Response;
use Slim\Routing\RouteContext;
use App\modules\phpgwapi\security\Sessions;
use App\modules\phpgwapi\security\Login;
use App\modules\phpgwapi\services\Settings;
use Psr\Http\Server\MiddlewareInterface;
use Sanitizer;

class SessionsMiddleware implements MiddlewareInterface
{
	protected $container;
	private $routePath;
	private $settings;
	private $requireJsonSession;

	public function __construct($container, bool $requireJsonSession = false)
	{
		$this->settings = $container->get('settings');
		$this->requireJsonSession = $requireJsonSession;
	}

	public function process(Request $request, RequestHandler $handler): Response
	{
		$serverSettings = Settings::getInstance()->get('server');
		if (!$serverSettings['isConnected'])
		{
			return $this->sendErrorResponse(['msg' => 'Not connected to server, check setup'], 400);
		}

		$second_pass = Sanitizer::get_var('login_second_pass', 'bool', 'COOKIE');

		$routeContext = RouteContext::fromRequest($request);
		$route = $routeContext->getRoute();


		// If there is no route, return 404
		if (empty($route))
		{
			return $this->sendErrorResponse(['msg' => 'route not found'], 404);
		}

		//get the route path
		$currentApp = '';

		if (isset($_GET['menuaction']) || isset($_POST['menuaction']))
		{
			if (isset($_GET['menuaction']))
			{
				list($currentApp, $class, $method) = explode('.', $_GET['menuaction']);
			}
			else
			{
				list($currentApp, $class, $method) = explode('.', $_POST['menuaction']);
			}
		}


		$this->routePath = $route->getPattern();
		$routePath_arr = explode('/', $this->routePath);
		$_currentApp = trim($routePath_arr[1], '[');
		$currentApp = $currentApp ? $currentApp : $_currentApp;

		$this->read_initial_settings($currentApp, $_currentApp);
		$sessions = Sessions::getInstance();
		$flags = Settings::getInstance()->get('flags');
		// On a bookingfrontend route, a ?bookingfrontendsession= from the client wins over the cookie
		$sessionid = $sessions->get_bookingfrontend_session_param();
		$verified = $sessions->verify($sessionid);
		if(!$verified && !empty($_GET['api_mode']))
		{
			return $this->sendErrorResponse(['msg' => 'A valid session could not be found'], 401);
		}
		if (!$verified && $this->requireJsonSession && $this->isJsonRequest($request))
		{
			return $this->sendSessionExpiredResponse();
		}

		if ($currentApp == 'login' && isset($_POST['login']) && isset($_POST['passwd']))
		{
			$login = $request->getParsedBody()['login'];
			$passwd = $request->getParsedBody()['passwd'];
			$sessionid = $sessions->create($login, $passwd);
			if (empty($sessionid))
			{
				return $this->sendErrorResponse(['msg' => 'A valid session could not be created'], 401);
			}

			$response = new Response();
			$response->getBody()->write(json_encode(['session_id' => $sessionid]));
			return $response->withHeader('Content-Type', 'application/json');
		}
		else if ($verified)
		{
			return $handler->handle($request);
		}
		else if (!$verified)
		{
			/*
			 * A frontend's guest login serves a request only on that frontend's own route.
			 * Named by the menuaction alone it would log anyone in as the guest and run this
			 * route's backend handler (/home/?menuaction=bookingfrontend.a.b), or on the root
			 * route a backend class of that module, under the backend's session name.
			 * A link to a frontend page on the root route is sent to the frontend's own route,
			 * with a ?bookingfrontendsession= kept: that route takes it anyway
			 */
			$guest_frontend = $currentApp === $_currentApp ? $currentApp : '';

			if (
				in_array($this->routePath, array('/', '/index.php'), true)
				&& in_array($currentApp, Sessions::GUEST_FRONTENDS, true)
			)
			{
				$query = $_GET;
				unset($query['click_history'], $query['sessionid'], $query[session_name()], $query['kp3']);
				\phpgw::redirect_link("/{$currentApp}/", $query);
			}

			if ($guest_frontend == 'bookingfrontend')
			{
				\App\modules\bookingfrontend\helpers\LoginHelper::process();
				return $handler->handle($request);
			}
			if ($guest_frontend == 'eventplannerfrontend')
			{
				\App\modules\eventplannerfrontend\helpers\LoginHelper::process();
				return $handler->handle($request);
			}

			if ($guest_frontend == 'activitycalendarfrontend')
			{
				\App\modules\activitycalendarfrontend\helpers\LoginHelper::process();
				return $handler->handle($request);
			}

			if ($guest_frontend == 'registration')
			{
				\App\modules\registration\helpers\LoginHelper::process();
				return $handler->handle($request);
			}

			if ($currentApp == 'mobilefrontend')
			{
				$process_login = new Login();
				$result = $process_login->login();
				if (!empty($result['session_id']))
				{
					Settings::getInstance()->set('flags', $flags);
					return $handler->handle($request);
				}
				else
				{
					$sessions->phpgw_setcookie('login_second_pass', true, 0);
					if (Sanitizer::get_var('menuaction', 'string', 'GET')  && Sanitizer::get_var('phpgw_return_as', 'string') != 'json')
					{
						unset($_GET['click_history']);
						unset($_GET['sessionid']);
						unset($_GET[session_name()]);
						unset($_GET['bookingfrontendsession']);
						unset($_GET['kp3']);
						$cookietime = time() + 60;
						$sessions->phpgw_setcookie('redirect', json_encode($_GET), $cookietime);
					}
					if ($this->isJsonRequest($request))
					{
						return $this->sendSessionExpiredResponse();
					}
					//					\phpgw::redirect_link('/login_ui');
					\phpgw::redirect_link('/login.php');
				}
				$response = new Response();
				return $response->withHeader('Content-Type', 'text/html');
			}
			else if ($second_pass)
			{
				// a stale second-pass cookie can land us here on the actual deep-link
				// request itself, so capture it before bouncing to the login form
				(new Login())->rememberRedirectDestination();
				$sessions->phpgw_setcookie('login_second_pass', false);
				if ($this->isJsonRequest($request))
				{
					return $this->sendSessionExpiredResponse();
				}
				\phpgw::redirect_link('/login_ui');
			}
			else
			{
				$process_login = new Login();
				$result = $process_login->login();
				if (!empty($result['session_id']))
				{
					if (!$currentApp)
					{
						\phpgw::redirect_link('/home/', array('cd' => 'yes'));
					}
					Settings::getInstance()->set('flags', $flags);
					return $handler->handle($request);
				}
				else
				{
					$sessions->phpgw_setcookie('login_second_pass', true, 0);

					/*Handled by the login process */
					// if (Sanitizer::get_var('menuaction', 'string', 'GET')  && Sanitizer::get_var('phpgw_return_as', 'string') != 'json')
					// {
					// 	unset($_GET['click_history']);
					// 	unset($_GET['sessionid']);
					// 	unset($_GET[session_name()]);
					// 	unset($_GET['bookingfrontendsession']);
					// 	unset($_GET['kp3']);
					// 	$cookietime = time() + 60;
					// 	$sessions->phpgw_setcookie('redirect', json_encode($_GET), $cookietime);
					// }

					if ($this->isJsonRequest($request))
					{
						return $this->sendSessionExpiredResponse();
					}
					\phpgw::redirect_link('/login.php');
					//\phpgw::redirect_link('/login_ui');
				}
				$response = new Response();
				return $response->withHeader('Content-Type', 'text/html');
			}
		}
		// Continue with the next middleware
		return $handler->handle($request);
	}


	/**
	 * Read the initial settings
	 *
	 * @param string $currentApp
	 * @param string $_currentApp custom frontend
	 *
	 * @return void
	 */

	private function read_initial_settings($currentApp, $custom_frontend = '')
	{
		$flags = Settings::getInstance()->get('flags');
		$flags['currentapp'] = $currentApp;

		if (isset($this->settings['session_name'][$custom_frontend]))
		{
			$flags['session_name'] = $this->settings['session_name'][$custom_frontend];
			$flags['custom_frontend'] = $custom_frontend;
		}

		Settings::getInstance()->set('flags', $flags);
	}

	/**
	 * Get the ip address of current users
	 *
	 * @return string ip address
	 */
	protected function _get_user_ip()
	{
		return \Sanitizer::get_var(
			'HTTP_X_FORWARDED_FOR',
			'ip',
			'SERVER',
			\Sanitizer::get_var('REMOTE_ADDR', 'ip', 'SERVER')
		);
	}


	/**
	 * Whether the request asks for JSON: a fetch with a JSON body, or a jQuery dataType 'json' call.
	 * A browser navigation sends neither header, so it still gets the login page
	 *
	 * @param Request $request
	 *
	 * @return bool
	 */
	private function isJsonRequest(Request $request): bool
	{
		return stripos($request->getHeaderLine('Content-Type'), 'application/json') !== false
			|| stripos($request->getHeaderLine('Accept'), 'application/json') !== false;
	}

	/**
	 * Answer a JSON request on an expired session with 401 instead of the redirect to login:
	 * the login page is useless to it, and an SSO login page can be cross-origin, which fetch cannot follow
	 *
	 * @return Response
	 */
	private function sendSessionExpiredResponse(): Response
	{
		return $this->sendErrorResponse(['error' => lang('session_expired_log_in_again'), 'sessionExpired' => true], 401);
	}

	/**
	 * Send an error response
	 *
	 * @param array $error
	 * @param int   $statusCode
	 *
	 * @return Response
	 */
	private function sendErrorResponse($error, $statusCode = 401): Response
	{
		$response = new Response();
		$response->getBody()->write(json_encode($error));
		return $response->withHeader('Content-Type', 'application/json')->withStatus($statusCode);
	}
}
