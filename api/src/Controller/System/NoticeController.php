<?php

namespace App\Controller\System;

use App\Controller\BaseController;
use App\Repository\System\SysNoticeRepository;
use App\Repository\System\SysUserNoticeRepository;
use App\Service\AuthService;
use App\Service\MercureService;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('system/notices', name: 'system.notice.')]
class NoticeController extends BaseController
{
  private SysNoticeRepository $noticeRepo;
  private SysUserNoticeRepository $userNoticeRepo;
  private MercureService $mercureService;
  public function __construct(SysNoticeRepository $_noticeRepo, SysUserNoticeRepository $_userNoticeRepo, AuthService $_authService, MercureService $_mercureService)
  {
    parent::__construct($_authService);
    $this->noticeRepo = $_noticeRepo;
    $this->userNoticeRepo = $_userNoticeRepo;
    $this->mercureService = $_mercureService;
  }

  #[Route('/page', name: 'page', methods: ['POST'])]
  public function page(Request $request): JsonResponse
  {
    $params = $request->toArray();
    $where = [];
    extract($params);
    if (isset($pageNum) && $pageNum) {
      $where["pageNum"] = $pageNum;
      $where['pageSize'] = $pageSize;
    }
    if (isset($publishTime) && $publishTime) {
      $where['publishTime'] = ["BETWEEN" => $publishTime];
    }
    if (isset($keywords) && $keywords) {
      $where['title'] = ["LIKE" => $keywords];
    }

    $data = $this->noticeRepo->page($where);
    return $this->success($data);
  }

  #[Route('/my-page', name: 'userPage', methods: ['GET'])]
  public function myPage(Request $request): JsonResponse
  {
    $params = $request->query->all();
    $currUser = $this->getCurrUser();
    if ($currUser) {
      $params['userId'] = $currUser->getId();
    }
    $data = $this->userNoticeRepo->page($params);
    return $this->success($data);
  }

  #[Route('', name: 'create', methods: ['POST'])]
  public function create(Request $request): JsonResponse
  {
    $data = $request->toArray();
    if (empty($data)) {
      return $this->error("参数错误");
    }
    $data["create_by"] = $this->getCurrUser()->getId();
    $role = $this->noticeRepo->create($data);
    if ($role) {
      return $this->success($role->toArray());
    } else {
      return $this->error();
    }
  }

  #[Route('/{id}', name: 'update', methods: ['PUT'])]
  public function update(Request $request, int $id): JsonResponse
  {
    $data = $request->toArray();
    if (empty($data)) {
      return $this->error("参数错误");
    }
    $role = $this->noticeRepo->update($id, $data);
    if ($role) {
      return $this->success($role->toArray());
    } else {
      return $this->error();
    }
  }

  #[Route('/{id}/status', name: 'setStatus', methods: ['PUT'])]
  public function setStatus(Request $request, int $id): JsonResponse
  {
    $data = $request->toArray();
    if (empty($data)) {
      return $this->error("参数错误");
    }
    $dept = $this->noticeRepo->update($id, $data);
    if ($dept) {
      return $this->success($dept->toArray());
    } else {
      return $this->error("更新失败");
    }
  }

  #[Route('/{id}/form', name: 'getFormData', methods: ['GET'])]
  public function getFormData(int $id): JsonResponse
  {
    $data = $this->noticeRepo->find($id);
    if ($data) {
      return $this->success($data->toArray());
    } else {
      return $this->error("数据不存在");
    }
  }


  #[Route('/{id}/detail', name: 'getFormData', methods: ['GET'])]
  public function getDetail(int $id): JsonResponse
  {
    $data = $this->noticeRepo->find($id);
    if ($data) {
      return $this->success($data->toArray());
    } else {
      return $this->error("数据不存在");
    }
  }

  #[Route('/read-all', name: 'read', methods: ['PUT'])]
  public function read(): JsonResponse
  {
    if (!$this->getCurrUser()) {
      return $this->error("用户不存在");
    }

    $this->userNoticeRepo->readAll($this->getCurrUser()->getId());

    return $this->success();
  }


  #[Route('/{id}/publish', name: 'publish', methods: ['PATCH'])]
  public function publish(int $id): JsonResponse
  {
    $notice = $this->noticeRepo->find($id);
    $notice->setPublishStatus(1)->setPublisher($this->getCurrUser());
    $this->noticeRepo->flush($notice);
    // 推送通知
    $this->mercureService->systemNotification($notice->getTitle(), $notice->getContent(), $notice->getLevelType());
    return $this->success($notice->toArray());
  }

  #[Route('/{id}/revoke', name: 'revoke', methods: ['PATCH'])]
  public function revoke(int $id): JsonResponse
  {
    $notice = $this->noticeRepo->find($id);
    $notice->setPublishStatus(0);
    $this->noticeRepo->flush($notice);
    //全站广播撤回：在线用户收到 system.noticeRevoke 后把该条从通知列表移除
    $this->mercureService->systemNoticeRevoke($id);
    return $this->success();
  }


  #[Route('/{ids}', name: 'delete', methods: ['DELETE'])]
  public function delete(string $ids): JsonResponse
  {
    $result = $this->noticeRepo->delete(explode(",", $ids));
    if ($result) {
      return $this->success(["ids" => $result]);
    } else {
      return $this->error("删除失败");
    }
  }
}
